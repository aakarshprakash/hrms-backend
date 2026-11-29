<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\KioskDevice;
use App\Models\Scopes\BranchScope;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\Attendance\PunchRecorder;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Shop punch devices: one shared phone or tablet at the counter where staff
 * punch with their employee code and a PIN -- for people without a phone
 * of their own, or who shouldn't need one.
 *
 *  - Admin: add a device for a branch (gets a pairing code), new code, revoke.
 *  - Device: pair with the code (once), show its branch, punch.
 *  - PIN: each employee sets their own (or an admin sets / resets it); five
 *    wrong tries lock that employee's PIN for 15 minutes.
 */
class KioskController extends Controller
{
    private const MAX_FAILURES = 5;

    private const LOCK_MINUTES = 15;

    // ── Admin ───────────────────────────────────────────────────────────

    public function index(): JsonResponse
    {
        $devices = KioskDevice::with('branch:id,name')->orderByDesc('id')->get()
            ->map(fn (KioskDevice $d) => $this->present($d));

        return response()->json(['data' => $devices]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:100'],
        ]);
        $this->authorizeBranch((int) $v['branch_id']);

        $device = KioskDevice::create($v + ['created_by' => $request->user()->id]);
        $code = $device->issuePairingCode();

        return response()->json([
            'data' => $this->present($device->fresh('branch')) + ['pairing_code' => $code],
            'message' => 'Device added. Enter the pairing code on the shop phone or tablet within 24 hours.',
        ], 201);
    }

    /** A fresh pairing code (to move the device to a new phone, or after the old code expired). */
    public function code(KioskDevice $device): JsonResponse
    {
        $this->authorizeBranch($device->branch_id);
        $code = $device->issuePairingCode();

        return response()->json([
            'data' => $this->present($device->fresh('branch')) + ['pairing_code' => $code],
            'message' => 'New pairing code issued. The device that used the old one has been signed out.',
        ]);
    }

    public function destroy(KioskDevice $device): JsonResponse
    {
        $this->authorizeBranch($device->branch_id);
        $device->forceFill(['revoked_at' => now(), 'token_hash' => null, 'pairing_code' => null])->save();

        return response()->json(['data' => null, 'message' => 'Device removed. It can no longer punch.']);
    }

    // ── PINs ────────────────────────────────────────────────────────────

    public function myPin(): JsonResponse
    {
        $employee = $this->actorEmployee();
        abort_unless($employee, 422, 'No employee profile found for this user.');

        return response()->json(['data' => ['set' => (bool) $employee->kiosk_pin, 'employee_code' => $employee->employee_code]]);
    }

    public function setMyPin(Request $request): JsonResponse
    {
        $employee = $this->actorEmployee();
        abort_unless($employee, 422, 'No employee profile found for this user.');
        $v = $request->validate(['pin' => ['required', 'string', 'regex:/^\d{4,6}$/', 'confirmed']], ['pin.regex' => 'Use 4 to 6 digits.']);
        $this->savePin($employee, $v['pin']);

        return response()->json(['data' => ['set' => true], 'message' => 'Punch PIN saved. Use it with your employee code on the shop device.']);
    }

    public function setEmployeePin(Request $request, Employee $employee): JsonResponse
    {
        $this->authorizeEmployeeVisible($employee);
        $this->authorizeBranch($employee->branch_id);
        $v = $request->validate(['pin' => ['nullable', 'string', 'regex:/^\d{4,6}$/']], ['pin.regex' => 'Use 4 to 6 digits.']);

        if (empty($v['pin'])) {
            $employee->forceFill(['kiosk_pin' => null, 'kiosk_pin_failures' => 0, 'kiosk_locked_until' => null])->save();

            return response()->json(['data' => ['set' => false], 'message' => 'Punch PIN cleared.']);
        }
        $this->savePin($employee, $v['pin']);

        return response()->json(['data' => ['set' => true], 'message' => 'Punch PIN set. Tell the employee their PIN in person.']);
    }

    // ── Device ──────────────────────────────────────────────────────────

    public function pair(Request $request): JsonResponse
    {
        $v = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v['code']));
        $context = app(TenantContext::class);

        $device = $context->withoutScoping(fn () => KioskDevice::withoutGlobalScope(BranchScope::class)->with('branch:id,name,timezone')
            ->where('pairing_code', $code)->whereNull('revoked_at')->where('pairing_expires_at', '>', now())->first());
        abort_unless($device, 422, 'That pairing code is wrong or has expired. Ask your admin for a new one.');

        $token = $context->runAs((int) $device->company_id, fn () => $device->pair());

        return response()->json(['data' => ['token' => $token] + $this->deviceInfo($device)], 201);
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->deviceInfo($request->attributes->get('kiosk'))]);
    }

    public function punch(Request $request, PunchRecorder $recorder, AttendanceProcessor $processor): JsonResponse
    {
        /** @var KioskDevice $device */
        $device = $request->attributes->get('kiosk');
        $v = $request->validate([
            'employee_code' => ['required', 'string', 'max:50'],
            'pin' => ['required', 'string', 'max:6'],
        ]);
        $wrong = 'Employee code or PIN is wrong.';

        $employee = Employee::withoutGlobalScope(BranchScope::class)->with('branch')
            ->where('branch_id', $device->branch_id)
            ->where('status', 'active')
            ->whereRaw('LOWER(employee_code) = ?', [strtolower(trim($v['employee_code']))])
            ->first();
        abort_unless($employee, 422, $wrong);

        if ($employee->kiosk_locked_until && $employee->kiosk_locked_until > now()) {
            abort(429, 'Too many wrong PINs. Try again in ' . max(1, (int) ceil(now()->diffInMinutes($employee->kiosk_locked_until))) . ' min, or ask your admin to reset your PIN.');
        }
        if (! $employee->kiosk_pin) {
            abort(422, 'You have no punch PIN yet. Set one in the PeopleNex app (Me → Punch PIN) or ask your admin.');
        }
        if (! Hash::check($v['pin'], $employee->kiosk_pin)) {
            $failures = $employee->kiosk_pin_failures + 1;
            $employee->forceFill([
                'kiosk_pin_failures' => $failures >= self::MAX_FAILURES ? 0 : $failures,
                'kiosk_locked_until' => $failures >= self::MAX_FAILURES ? now()->addMinutes(self::LOCK_MINUTES) : null,
            ])->save();
            abort(422, $wrong);
        }
        if ($employee->kiosk_pin_failures) {
            $employee->forceFill(['kiosk_pin_failures' => 0])->save();
        }

        $now = CarbonImmutable::now('UTC');
        $date = $processor->dayFor($employee, $now);
        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $date)->first();
        abort_if($attendance?->locked_at, 422, 'Attendance for today is locked by payroll.');
        abort_if($attendance?->check_in && $attendance?->check_out, 422, 'You have already punched in and out today.');

        $direction = $attendance?->check_in ? 'out' : 'in';
        abort_if($direction === 'out' && $now->lt(CarbonImmutable::instance($attendance->check_in)->addMinutes(2)), 422,
            'You punched in less than 2 minutes ago.');

        $recorder->recordForEmployee($employee, 'kiosk', $now, [
            'direction' => $direction,
            'ip_address' => $request->ip(),
            'payload' => ['kiosk_device_id' => $device->id, 'kiosk' => $device->name],
        ]);
        $processor->processEmployee($employee, $date, $date);
        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $date)->first();

        $first = $employee->first_name;
        $message = $direction === 'in'
            ? ($attendance?->status === 'late' ? "Welcome, {$first}. Punched in — {$attendance->late_by_minutes} min late." : "Welcome, {$first}. Punched in.")
            : "Bye, {$first}. Punched out.";

        return response()->json(['data' => [
            'name' => trim("{$employee->first_name} {$employee->last_name}"),
            'direction' => $direction,
            'at' => $now->toIso8601String(),
            'status' => $attendance?->status,
            'worked_minutes' => $direction === 'out' ? $attendance?->worked_minutes : null,
        ], 'message' => $message]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function savePin(Employee $employee, string $pin): void
    {
        $employee->forceFill(['kiosk_pin' => Hash::make($pin), 'kiosk_pin_failures' => 0, 'kiosk_locked_until' => null])->save();
    }

    private function deviceInfo(KioskDevice $device): array
    {
        $branch = $device->branch ?? Branch::withoutGlobalScope(BranchScope::class)->find($device->branch_id);
        $company = app(TenantContext::class)->withoutScoping(fn () => \App\Models\Company::find($device->company_id));

        return [
            'device' => ['id' => $device->id, 'name' => $device->name],
            'branch' => ['id' => $branch?->id, 'name' => $branch?->name, 'timezone' => $branch?->timezone],
            'company' => ['name' => $company?->name, 'logo_url' => $company?->logo_url],
        ];
    }

    private function present(KioskDevice $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'branch' => $d->branch?->only(['id', 'name']),
            'state' => $d->state(),
            'pairing_expires_at' => $d->pairing_expires_at?->toIso8601String(),
            'paired_at' => $d->paired_at?->toIso8601String(),
            'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }
}
