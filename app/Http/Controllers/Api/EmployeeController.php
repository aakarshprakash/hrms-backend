<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeCodes;
use App\Services\Users\AccountMailer;
use App\Services\Users\PasswordResetter;
use App\Support\Access\RoleGrants;
use App\Support\Access\Roles;
use App\Support\Billing\Limits;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $user = $request->user();

        // fields=lite: a light list for dropdowns/pickers (no relations, avatars or sensitive fields).
        $lite = $request->input('fields') === 'lite';

        $query = $lite
            ? Employee::select(['id', 'first_name', 'last_name', 'employee_code', 'biometric_emp_code', 'branch_id', 'department_id', 'designation_id', 'user_id', 'status'])->visibleTo($user)
            : Employee::with(['department', 'designation', 'user', 'branch', 'media', 'payrollGroup:id,name,color'])->visibleTo($user);

        if ($branchId = $this->requestedBranchId()) {
            $query->where('branch_id', $branchId);
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->integer('department_id'));
        }

        if ($request->filled('designation_id')) {
            $query->where('designation_id', $request->integer('designation_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        // payroll_group_id=<id> | none (in no group)
        if ($request->filled('payroll_group_id')) {
            $request->input('payroll_group_id') === 'none'
                ? $query->whereNull('payroll_group_id')
                : $query->where('payroll_group_id', $request->integer('payroll_group_id'));
        }

        // biometric=mapped | unmapped (has / lacks a device code)
        if ($request->input('biometric') === 'mapped') {
            $query->whereNotNull('biometric_emp_code')->where('biometric_emp_code', '!=', '');
        } elseif ($request->input('biometric') === 'unmapped') {
            $query->where(fn ($q) => $q->whereNull('biometric_emp_code')->orWhere('biometric_emp_code', ''));
        }

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$search}%"])
                  ->orWhere('employee_code', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('biometric_emp_code', $search);
            });
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 200);
        $employees = $query->orderBy('first_name')->paginate($perPage);

        if ($lite) {
            return response()->json([
                'data' => collect($employees->items())->map(fn (Employee $e) => $e->setAppends(['full_name'])),
                'meta' => ['total' => $employees->total(), 'current_page' => $employees->currentPage(), 'last_page' => $employees->lastPage(), 'per_page' => $employees->perPage()],
            ]);
        }

        // Rows are already within the user's scope, so one permission check covers them all.
        $canSeeSensitive = $user->can('employees.sensitive');
        if ($canSeeSensitive && collect($employees->items())->contains(fn (Employee $e) => $e->id !== $user->employee_id)) {
            \App\Support\Auth\SecurityAudit::piiViewed($user, null, ['page' => $employees->currentPage(), 'rows' => count($employees->items()), 'search' => $request->input('search')]);
        }

        return response()->json([
            'data' => collect($employees->items())->map(
                fn (Employee $e) => ($canSeeSensitive || $e->id === $user->employee_id) ? $e->revealSensitive() : $e->maskSensitive()
            ),
            'meta' => [
                'total'        => $employees->total(),
                'current_page' => $employees->currentPage(),
                'last_page'    => $employees->lastPage(),
                'per_page'     => $employees->perPage(),
            ],
        ]);
    }

    /** Automatic employee numbering: the settings and the code the next hire would get. */
    public function codeSettings(EmployeeCodes $codes, TenantContext $context): JsonResponse
    {
        return response()->json(['data' => $codes->settings($context->company()) + ['next' => $codes->next()]]);
    }

    public function updateCodeSettings(Request $request, EmployeeCodes $codes, TenantContext $context): JsonResponse
    {
        $v = $request->validate([
            'auto' => ['required', 'boolean'],
            'prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9\/\-_]*$/'],
            'digits' => ['required', 'integer', 'min:1', 'max:8'],
            'start' => ['required', 'integer', 'min:1', 'max:99999999'],
        ], ['prefix.regex' => 'Use letters, numbers, - / or _ in the prefix.']);
        $v['prefix'] = strtoupper((string) ($v['prefix'] ?? ''));

        $company = $context->company();
        $settings = $company->settings ?? [];
        $settings['employee_code'] = $v;
        $company->forceFill(['settings' => $settings])->save();

        activity('organisation')->causedBy($request->user())->event('employee_code_settings')->withProperties($v)
            ->log('Automatic employee codes ' . ($v['auto'] ? 'turned on' : 'turned off'));

        return response()->json([
            'data' => $codes->settings($company->fresh()) + ['next' => $codes->next($company->fresh())],
            'message' => $v['auto'] ? 'New employees will be numbered automatically.' : 'Employee codes will be entered by hand.',
        ]);
    }

    public function store(StoreEmployeeRequest $request, TenantContext $context): JsonResponse
    {
        $this->authorize('create', Employee::class);
        $this->authorizeBranch($request->integer('branch_id'));

        if ($request->input('status', 'active') === 'active') {
            Limits::assertCanAdd($context->company(), 'employees');
        }

        $excluded = ['password', 'role', 'create_login', 'password_option', 'send_welcome_email'];
        $attributes = $request->safe()->except($excluded);
        $attributes = $this->withoutUnauthorizedSensitive($request->user(), null, $attributes);
        $attributes['last_name'] = (string) ($attributes['last_name'] ?? '');

        // Resolve (and authorize) the login role before writing anything.
        $role = $request->boolean('create_login')
            ? RoleGrants::assignable($request->user(), $request->input('role') ?: Roles::EMPLOYEE)
            : null;

        try {
            [$employee, $credentials] = DB::transaction(function () use ($request, $attributes, $role) {
                if (blank($attributes['employee_code'] ?? null)) {
                    $attributes['employee_code'] = app(EmployeeCodes::class)->claim();
                }
                $employee = Employee::create($attributes);
                $credentials = null;

                if ($role) {
                    $plainPassword = $this->generatePassword($request);

                    $user = User::create([
                        'name'        => $employee->full_name,
                        'email'       => strtolower($employee->email),
                        'phone'       => $employee->phone,
                        'password'    => Hash::make($plainPassword),
                        'user_type'   => 'employee',
                        'employee_id' => $employee->id,
                        'branch_id'   => $employee->branch_id,
                        'must_change_password' => true,
                    ]);
                    $user->assignRole($role);
                    $employee->update(['user_id' => $user->id]);

                    $credentials = [
                        'email' => $user->email,
                        'password' => $plainPassword,
                        'email_sent' => false,
                    ];
                }

                return [$employee->load(['department', 'designation', 'branch', 'user']), $credentials];
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Almost always the login email colliding with an existing user
            // (a concurrent request slipping past the pre-check). Never
            // surface the raw SQL to the client.
            report($e);

            throw ValidationException::withMessages([
                'email' => 'This email is already used by another account. Use a different email, or turn off login creation for this employee.',
            ]);
        }

        // Opening leave balances by policy (the nightly run would do it too).
        try {
            app(\App\Services\Leave\LeaveAccrualService::class)
                ->syncEmployee($employee, \Carbon\CarbonImmutable::now($employee->branch?->timezone ?: config('app.timezone')));
        } catch (\Throwable $e) {
            report($e);
        }

        if ($credentials && $request->boolean('send_welcome_email', true)) {
            app(AccountMailer::class)->loginCreated($employee->user, $credentials['password']);
            $credentials['email_sent'] = true;
        }

        return response()->json([
            'data' => $this->present($employee),
            'credentials' => $credentials,
            'message' => 'Employee created successfully.',
        ], 201);
    }

    /**
     * 'manual' uses the admin-supplied password; anything else auto-generates
     * a random one. Either way the employee must change it at first login.
     * (No date-of-birth option: anyone who knows the DOB could log in.)
     */
    private function generatePassword(Request $request): string
    {
        return match ($request->input('password_option', 'auto')) {
            'manual' => (string) $request->input('password'),
            default => Str::password(10, letters: true, numbers: true, symbols: false, spaces: false),
        };
    }

    /** Quick reset from an employee's profile; creates their login first when they don't have one. */
    public function resetPassword(Request $request, Employee $employee, PasswordResetter $resetter): JsonResponse
    {
        $this->authorize('view', $employee);
        $v = $request->validate(PasswordResetter::rules());

        $credentials = $resetter->resetForEmployee($request->user(), $employee->load('user'), $v['mode'] ?? 'auto', $v['password'] ?? null, $v['send_email'] ?? true);

        return response()->json([
            'credentials' => $credentials,
            'message' => $credentials['created'] ? 'Login created.' : 'Password reset.',
        ]);
    }

    public function show(Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        $employee->load(['department', 'designation', 'user', 'branch', 'reportingManager', 'directReports', 'payrollGroup:id,name,color']);

        return response()->json([
            'data' => $this->present($employee),
            'message' => 'Employee retrieved successfully.',
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        $attributes = $request->validated();

        if (isset($attributes['branch_id']) && (int) $attributes['branch_id'] !== $employee->branch_id) {
            $this->authorizeBranch((int) $attributes['branch_id'], 'You cannot move an employee to a branch you do not manage.');
        }

        if (($attributes['reporting_manager_id'] ?? null) === $employee->id) {
            throw ValidationException::withMessages(['reporting_manager_id' => 'An employee cannot report to themselves.']);
        }

        $attributes = $this->withoutUnauthorizedSensitive($request->user(), $employee, $attributes);

        DB::transaction(function () use ($request, $employee, $attributes) {
            $employee->update($attributes);

            if ($employee->wasChanged('email')) {
                app(PasswordResetter::class)->syncLoginEmail($request->user(), $employee);
            }

            if ($employee->wasChanged('status') && $employee->status === 'terminated') {
                $this->blockLogin($employee);
            }
        });

        // A newly mapped device code pulls in punches recorded before the mapping.
        if ($employee->wasChanged('biometric_emp_code') && $employee->biometric_emp_code) {
            $dates = app(\App\Services\Attendance\PunchRecorder::class)->relinkUnmatched($employee);
            if ($dates) {
                app(\App\Services\Attendance\AttendanceProcessor::class)->processAffected([$employee->id => $dates]);
            }
        }

        return response()->json([
            'data' => $this->present($employee->fresh(['department', 'designation', 'user', 'branch'])),
            'message' => 'Employee updated successfully.',
        ]);
    }

    public function uploadAvatar(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('updateAvatar', $employee);

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpeg,png,gif,webp', 'max:4096'],
        ]);

        $employee->addMediaFromRequest('avatar')->toMediaCollection('avatar');

        return response()->json([
            'data' => $this->present($employee->fresh(['media'])),
            'message' => 'Avatar updated successfully.',
        ]);
    }

    public function destroy(Employee $employee): JsonResponse
    {
        $this->authorize('delete', $employee);

        DB::transaction(function () use ($employee) {
            $employee->update(['status' => 'terminated', 'date_of_leaving' => $employee->date_of_leaving
                ?? now($employee->branch?->timezone ?: config('app.timezone'))->toDateString()]); // the branch's today, not UTC's

            $this->blockLogin($employee);
        });

        return response()->json([
            'data' => null,
            'message' => 'Employee terminated successfully.',
        ], 204);
    }

    /** A terminated employee's login stops working immediately. The Owner's login is never blocked. */
    private function blockLogin(Employee $employee): void
    {
        if ($employee->user && ! $employee->user->isTenantAdmin()) {
            $employee->user->forceFill(['is_active' => false])->save();
            $employee->user->tokens()->delete();
        }
    }

    /** Mask bank / PAN / Aadhaar unless the viewer may see them. */
    private function present(Employee $employee): Employee
    {
        if (! request()->user()->can('viewSensitive', $employee)) {
            return $employee->maskSensitive();
        }
        \App\Support\Auth\SecurityAudit::piiViewed(request()->user(), $employee);

        return $employee->revealSensitive();
    }

    /** Sensitive fields are silently dropped from a write the user isn't cleared for. */
    private function withoutUnauthorizedSensitive(User $user, ?Employee $employee, array $attributes): array
    {
        $allowed = $employee ? $user->can('viewSensitive', $employee) : $user->can('employees.sensitive');
        // Which payroll run pays someone is payroll's call, not HR's.
        if (! $user->can('payroll.manage')) {
            unset($attributes['payroll_group_id']);
        }

        return $allowed ? $attributes : array_diff_key($attributes, array_flip(Employee::SENSITIVE));
    }
}
