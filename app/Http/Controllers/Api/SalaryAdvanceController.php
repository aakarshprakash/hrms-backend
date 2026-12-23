<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeLoan;
use App\Models\SalaryAdvanceRequest;
use App\Models\User;
use App\Services\ApprovalWorkflowService;
use App\Services\Payroll\LoanService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Salary advance requests. An employee asks for an amount (and over how many
 * months to repay it). The request goes through the branch's "salary_advance"
 * approval flow (e.g. HR -> Branch Admin); any approver may change the amount
 * or months, and the final approval records a salary advance that payroll
 * deducts automatically. Notifications come from the approval workflow.
 */
class SalaryAdvanceController extends Controller
{
    public function __construct(private LoanService $loans, private ApprovalWorkflowService $workflow)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $manager = $user->can('payroll.manage') || $user->can('leaves.approve');
        $request->validate(['status' => ['nullable', 'in:pending,approved,rejected,cancelled,all'], 'mine' => ['nullable', 'boolean']]);

        $query = SalaryAdvanceRequest::with(['employee:id,employee_code,first_name,last_name,branch_id,designation_id', 'employee.designation:id,title', 'decider:id,name', 'approvalActions'])
            ->latest('id');
        if ($manager && ! $request->boolean('mine')) {
            $query->visibleTo($user);
        } else {
            $query->where('employee_id', $this->actorEmployee()?->id ?? 0);
        }
        if (($status = $request->input('status', 'all')) !== 'all') {
            $query->where('status', $status);
        }

        $rows = $query->limit(200)->get();

        // The employee's own picture: what's still being recovered from salary.
        $mine = null;
        if ($employee = $this->actorEmployee()) {
            $active = EmployeeLoan::where('employee_id', $employee->id)->where('status', 'active')->get()
                ->map(fn ($l) => $this->loans->present($l))->where('state', 'active');
            $mine = [
                'outstanding' => round($active->sum('outstanding'), 2),
                'next_deduction' => round($active->sum(fn ($l) => (float) ($l['schedule'][0]['amount'] ?? 0)), 2),
                'next_month' => $active->pluck('schedule.0.label')->filter()->first(),
                'pending' => $rows->where('employee_id', $employee->id)->where('status', 'pending')->count(),
            ];
        }

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->present($r, $user))->values(),
            'mine' => $mine,
            'pending' => $manager ? SalaryAdvanceRequest::visibleTo($user)->where('status', 'pending')->count() : 0,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->actorEmployee();
        abort_unless($employee, 422, 'No employee profile found for this user.');
        $v = $request->validate([
            'amount' => ['required', 'numeric', 'min:100', 'max:10000000'],
            'recover_months' => ['required', 'integer', 'min:1', 'max:12'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        abort_if(SalaryAdvanceRequest::where('employee_id', $employee->id)->where('status', 'pending')->exists(), 422,
            'You already have an advance request waiting. Cancel it or wait for a decision.');

        $advance = DB::transaction(function () use ($v, $employee, $request) {
            $advance = SalaryAdvanceRequest::create($v + ['employee_id' => $employee->id, 'status' => 'pending']);
            $this->workflow->submitForApproval($advance, 'salary_advance', $employee->branch_id, $request->user());
            // A flow with no steps approves at once.
            if ($advance->fresh()->status === 'approved') {
                $this->recordLoan($advance->fresh('employee'), $request->user(), []);
            }

            return $advance->fresh(['employee', 'approvalActions']);
        });

        return response()->json([
            'data' => $this->present($advance, $request->user()),
            'message' => $advance->status === 'approved' ? 'Advance approved.' : 'Advance request sent. You’ll be notified when it’s decided.',
        ], 201);
    }

    public function cancel(SalaryAdvanceRequest $advance): JsonResponse
    {
        abort_unless($advance->employee_id === $this->actorEmployee()?->id, 403, 'You can only cancel your own request.');
        abort_unless($advance->status === 'pending', 422, 'Only a request that is still waiting can be cancelled.');
        $advance->update(['status' => 'cancelled']); // inboxes only list pending requests, so its open steps drop out

        return response()->json(['data' => $this->present($advance, request()->user()), 'message' => 'Request cancelled.']);
    }

    public function approve(Request $request, SalaryAdvanceRequest $advance): JsonResponse
    {
        $user = $request->user();
        $v = $request->validate([
            'amount' => ['sometimes', 'numeric', 'min:1', 'max:10000000'],
            'recover_months' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'start_month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'start_year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // Row lock: two approvers clicking at once must not create two loans.
        [$advance, $loan] = DB::transaction(function () use ($advance, $user, $v) {
            $advance = SalaryAdvanceRequest::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            $this->workflow->authorizeApprover($advance, $user);

            $changes = array_filter(['amount' => $v['amount'] ?? null, 'recover_months' => $v['recover_months'] ?? null], fn ($x) => $x !== null);
            // Keep the first-deduction month an earlier approver picked for the final approval (QA-05).
            $start = array_filter(['start_month' => $v['start_month'] ?? null, 'start_year' => $v['start_year'] ?? null], fn ($x) => $x !== null);
            if ($start) {
                $advance->update($start);
            }
            if ($changes) {
                $advance->update($changes);
                // Raised above the "Owner must approve" limit: the Company Owner gets a step too.
                $this->workflow->requireOwnerIfOverLimit($advance, 'salary_advance', $advance->employee->branch_id, $user);
            }
            $this->workflow->approve($advance, $user, $v['note'] ?? null);
            $advance->refresh();

            return [$advance, $advance->status === 'approved' ? $this->recordLoan($advance->load('employee'), $user, $v) : null];
        });

        $fresh = $advance->fresh(['employee', 'decider', 'approvalActions']);
        $presented = $this->present($fresh, $user);
        if (! $loan) {
            return response()->json([
                'data' => $presented,
                'message' => 'Approved. Now waiting for ' . ($presented['waiting_for'] ?? 'the next approver') . '.',
            ]);
        }

        return response()->json([
            'data' => $presented,
            'message' => sprintf('Approved. ₹%s will be recovered in %d monthly instalment(s) of ₹%s from %s.',
                number_format((float) $loan->principal), $loan->tenure_months, number_format((float) $loan->emi),
                CarbonImmutable::create($loan->start_year, $loan->start_month, 1)->format('M Y')),
        ]);
    }

    public function reject(Request $request, SalaryAdvanceRequest $advance): JsonResponse
    {
        $user = $request->user();
        $v = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $advance = DB::transaction(function () use ($advance, $user, $v) {
            $advance = SalaryAdvanceRequest::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            $this->workflow->authorizeApprover($advance, $user);
            $this->workflow->reject($advance, $user, $v['note'] ?? null);
            $advance->update(['decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $v['note'] ?? null]);

            return $advance;
        });

        return response()->json(['data' => $this->present($advance->fresh(['employee', 'decider', 'approvalActions']), $user), 'message' => 'Request rejected.']);
    }

    /** The salary advance payroll recovers, recorded on final approval. */
    private function recordLoan(SalaryAdvanceRequest $advance, User $by, array $v): EmployeeLoan
    {
        $tz = \App\Support\Tenancy\OrgTime::zone(app(TenantContext::class)->company());
        $now = CarbonImmutable::now($tz);

        $loan = $this->loans->create($advance->employee, [
            'type' => 'advance',
            'principal' => $advance->amount,
            'interest_rate' => 0,
            'tenure_months' => $advance->recover_months,
            'start_month' => $advance->start_month ?? $now->month,
            'start_year' => $advance->start_year ?? $now->year,
            'disbursed_on' => $now->toDateString(),
            'reason' => $advance->reason,
        ], $by);

        $advance->update([
            'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $v['note'] ?? null,
            'employee_loan_id' => $loan->id, 'amount' => $loan->principal, 'recover_months' => $loan->tenure_months,
        ]);

        return $loan;
    }

    private function present(SalaryAdvanceRequest $r, ?User $viewer): array
    {
        $e = $r->employee;
        $current = $r->relationLoaded('approvalActions') ? $r->approvalActions->where('status', 'pending')->sortBy('step_number')->first() : null;

        return [
            'id' => $r->id,
            'employee' => $e ? ['id' => $e->id, 'name' => trim("{$e->first_name} {$e->last_name}"), 'employee_code' => $e->employee_code,
                'designation' => $e->designation?->title] : null,
            'amount' => (float) $r->amount,
            'recover_months' => $r->recover_months,
            'emi' => round((float) $r->amount / max(1, $r->recover_months), 2),
            'reason' => $r->reason,
            'status' => $r->status,
            'waiting_for' => $current ? $this->workflow->describe($current->approver_type ?: ApprovalWorkflowService::ANY) : null,
            'can_decide' => $viewer && $r->status === 'pending' && $this->workflow->canAct($r, $viewer),
            'decision_note' => $r->decision_note,
            'decided_by' => $r->decider?->name,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'employee_loan_id' => $r->employee_loan_id,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
