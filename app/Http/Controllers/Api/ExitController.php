<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeExit;
use App\Services\ApprovalWorkflowService;
use App\Services\CertificateResolverService;
use App\Services\Exits\DefaultLetters;
use App\Services\Exits\ExitWorkflow;
use App\Support\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exit & full-and-final settlement, from the employee screen (no separate module):
 * initiate → edit worksheet → submit → approve (paid via payroll) → closed.
 */
class ExitController extends Controller
{
    public function __construct(
        private readonly ExitWorkflow $workflow,
        private readonly ApprovalWorkflowService $approvals,
    ) {
    }

    /** The employee's current exit (latest one that wasn't cancelled), or null. */
    public function forEmployee(Employee $employee): JsonResponse
    {
        $this->authorizeEmployeeVisible($employee);
        $exit = EmployeeExit::where('employee_id', $employee->id)->where('status', '!=', 'cancelled')->latest('id')->first();

        return response()->json(['data' => $exit ? $this->present($exit) : null]);
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        $this->authorizeEmployeeVisible($employee);
        $this->authorizeBranch($employee->branch_id, 'You cannot manage employees of this branch.');
        $data = $request->validate(array_merge($this->rules(true), ['last_working_day' => ['required', 'date', 'after_or_equal:resignation_date']]));
        abort_if($employee->date_of_joining && CarbonImmutable::parse($data['last_working_day'])->lt($employee->date_of_joining), 422,
            'The last working day is before the date of joining.');

        $exit = $this->workflow->initiate($employee, $data, $request->user());

        return response()->json(['data' => $this->present($exit), 'message' => 'Exit initiated. The login stays active until the last working day.'], 201);
    }

    public function show(EmployeeExit $exit): JsonResponse
    {
        $this->authorizeEmployeeVisible($exit->employee_id);

        return response()->json(['data' => $this->present($exit)]);
    }

    public function update(Request $request, EmployeeExit $exit): JsonResponse
    {
        $this->authorizeExit($exit);
        $data = $request->validate($this->rules(false) + [
            'lines' => ['sometimes', 'array', 'max:100'],
            'lines.*.key' => ['nullable', 'string', 'max:40'],
            'lines.*.label' => ['nullable', 'string', 'max:120'],
            'lines.*.side' => ['nullable', Rule::in(['earning', 'deduction'])],
            'lines.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.reason' => ['nullable', 'string', 'max:255'],
        ]);
        $resignation = $data['resignation_date'] ?? $exit->resignation_date->toDateString();
        $lastDay = $data['last_working_day'] ?? $exit->last_working_day->toDateString();
        abort_if(CarbonImmutable::parse($lastDay)->lt(CarbonImmutable::parse($resignation)), 422, 'The last working day must be on or after the resignation date.');

        $this->workflow->update($exit, $data, $request->user());

        return response()->json(['data' => $this->present($exit->fresh()), 'message' => 'Settlement saved.']);
    }

    public function submit(Request $request, EmployeeExit $exit): JsonResponse
    {
        $this->authorizeExit($exit);
        $this->workflow->submit($exit, $request->user());
        $exit->refresh();

        return response()->json(['data' => $this->present($exit), 'message' => $exit->status === 'approved'
            ? 'Settlement approved and added to payroll.' : 'Settlement sent for approval.']);
    }

    public function approve(Request $request, EmployeeExit $exit): JsonResponse
    {
        // Row lock: two approvers acting at once must not both advance the same step (or post to payroll twice).
        DB::transaction(function () use ($request, $exit) {
            $locked = EmployeeExit::whereKey($exit->id)->lockForUpdate()->firstOrFail();
            $this->authorizeDecision($request, $locked);
            $this->approvals->approve($locked, $request->user(), $request->input('comments'));
        });
        $exit->refresh();

        return response()->json(['data' => $this->present($exit), 'message' => $exit->status === 'approved'
            ? 'Settlement approved and added to ' . ($exit->settlement['posted']['month'] ?? 'the') . ' payroll.'
            : 'Approved. Waiting for the next approver.']);
    }

    public function reject(Request $request, EmployeeExit $exit): JsonResponse
    {
        $request->validate(['comments' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $exit) {
            $locked = EmployeeExit::whereKey($exit->id)->lockForUpdate()->firstOrFail();
            $this->authorizeDecision($request, $locked);
            $this->approvals->reject($locked, $request->user(), $request->input('comments'));
        });

        return response()->json(['data' => $this->present($exit->fresh()), 'message' => 'Settlement sent back to HR.']);
    }

    public function cancel(Request $request, EmployeeExit $exit): JsonResponse
    {
        $this->authorizeExit($exit);
        $this->workflow->cancel($exit, $request->user(), $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null);

        return response()->json(['data' => null, 'message' => 'Exit cancelled.']);
    }

    /** HR records the settlement as paid without waiting for the run to be finalized. */
    public function markPaid(Request $request, EmployeeExit $exit): JsonResponse
    {
        $this->authorizeExit($exit);
        $this->workflow->close($exit, 'manual', $request->user());

        return response()->json(['data' => $this->present($exit->fresh()), 'message' => 'Settlement marked paid. The employee is now exited and their login is disabled.']);
    }

    public function statement(Request $request, EmployeeExit $exit): Response
    {
        $this->authorizeEmployeeVisible($exit->employee_id);
        $exit->load(['employee' => fn ($q) => $q->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->with(['branch.company', 'designation']), 'preparer:id,name', 'approver:id,name']);
        $this->logExport($request, $exit, 'statement');

        return Pdf::loadView('fnf_statement', ['exit' => $exit])->setPaper('a4')
            ->download('FnF-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $exit->employee->employee_code) . '.pdf');
    }

    public function letter(Request $request, EmployeeExit $exit): Response
    {
        $this->authorizeEmployeeVisible($exit->employee_id);
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(DefaultLetters::TYPES))]])['type'];
        abort_if($exit->status === 'cancelled', 422, 'This exit was cancelled.');
        $employee = $exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->firstOrFail();
        $employee->date_of_leaving ??= $exit->last_working_day;

        $template = DefaultLetters::templateFor($employee, $type, $request->user()->id);
        $html = view('certificate_pdf', [
            'resolvedHtml' => app(CertificateResolverService::class)->resolve($template->html_body, $employee),
            'headerHtml' => $template->header_html,
            'footerHtml' => $template->footer_html,
            'logoPath' => $template->logo_path ? storage_path('app/public/' . $template->logo_path) : null,
            'signaturePath' => $template->signature_path ? storage_path('app/public/' . $template->signature_path) : null,
        ])->render();
        $this->logExport($request, $exit, $type);

        return Pdf::loadHtml($html)->setPaper('a4')->download(ucfirst($type) . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $employee->employee_code) . '.pdf');
    }

    public function settings(Request $request): JsonResponse
    {
        $company = Company::find(app(TenantContext::class)->id());

        return response()->json(['data' => ['encashment_divisor' => (int) data_get($company?->settings, 'exit.encashment_divisor', 26)]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['encashment_divisor' => ['required', 'integer', Rule::in([26, 30])]]);
        $company = Company::findOrFail(app(TenantContext::class)->id());
        $settings = $company->settings ?? [];
        data_set($settings, 'exit.encashment_divisor', (int) $data['encashment_divisor']);
        $company->forceFill(['settings' => $settings])->save();

        return response()->json(['data' => $data, 'message' => 'Exit settings saved.']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'type' => [$req, Rule::in(EmployeeExit::TYPES)],
            'resignation_date' => [$req, 'date'],
            'last_working_day' => [$req, 'date'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'notice_period_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'notice_action' => ['sometimes', Rule::in(EmployeeExit::NOTICE_ACTIONS)],
            'encashment_divisor' => ['sometimes', 'integer', Rule::in([26, 30])],
        ];
    }

    private function authorizeExit(EmployeeExit $exit): void
    {
        $employee = $this->authorizeEmployeeVisible($exit->employee_id);
        $this->authorizeBranch($employee->branch_id, 'You cannot manage employees of this branch.');
    }

    /** Maker / checker: whoever prepared it can't approve it -- except the Owner. */
    private function authorizeDecision(Request $request, EmployeeExit $exit): void
    {
        $user = $request->user();
        abort_unless($exit->status === 'pending', 422, 'This settlement is not waiting for approval.');
        abort_if($exit->prepared_by === $user->id && ! $user->isTenantAdmin(), 403, 'Someone other than the preparer must approve this settlement.');
        $this->approvals->authorizeApprover($exit, $user);
    }

    private function present(EmployeeExit $exit): array
    {
        $exit->loadMissing(['preparer:id,name', 'approver:id,name', 'payrollRun:id,month,year,status']);
        $user = request()->user();
        $pending = $exit->status === 'pending';

        return $exit->toArray() + [
            'timeline' => $this->approvals->timeline($exit),
            'can' => [
                'manage' => $user->can('exits.manage') && ($exit->isEditable() || $pending),
                'approve' => $pending && $user->can('exits.approve')
                    && ($exit->prepared_by !== $user->id || $user->isTenantAdmin()) && $this->approvals->canAct($exit, $user),
                'mark_paid' => $user->can('exits.manage') && $exit->status === 'approved',
            ],
        ];
    }

    private function logExport(Request $request, EmployeeExit $exit, string $what): void
    {
        activity('exit')->performedOn($exit)->causedBy($request->user())->event('export')
            ->withProperties(['document' => $what, 'ip' => $request->ip()])->log("Downloaded {$what} PDF");
    }
}
