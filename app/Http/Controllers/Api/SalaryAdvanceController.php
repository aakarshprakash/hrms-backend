<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeLoan;
use App\Models\SalaryAdvanceRequest;
use App\Models\User;
use App\Services\Notifications\Notifier;
use App\Services\Payroll\LoanService;
use App\Support\Notifications\NotificationMessage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Salary advance requests. An employee asks for an amount (and over how many
 * months to repay it); a payroll manager approves -- possibly changing the
 * amount or months -- which records a salary advance that payroll deducts
 * automatically, or rejects it with a note. Both sides are notified.
 */
class SalaryAdvanceController extends Controller
{
    public function __construct(private LoanService $loans, private Notifier $notifier)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $manager = $user->can('payroll.manage');
        $request->validate(['status' => ['nullable', 'in:pending,approved,rejected,cancelled,all'], 'mine' => ['nullable', 'boolean']]);

        $query = SalaryAdvanceRequest::with(['employee:id,employee_code,first_name,last_name,branch_id,designation_id', 'employee.designation:id,title', 'decider:id,name'])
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
            'data' => $rows->map(fn ($r) => $this->present($r))->values(),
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

        $advance = SalaryAdvanceRequest::create($v + ['employee_id' => $employee->id, 'status' => 'pending']);
        $this->notifyApprovers($advance->load('employee'));

        return response()->json(['data' => $this->present($advance), 'message' => 'Advance request sent. You’ll be notified when it’s decided.'], 201);
    }

    public function cancel(SalaryAdvanceRequest $advance): JsonResponse
    {
        abort_unless($advance->employee_id === $this->actorEmployee()?->id, 403, 'You can only cancel your own request.');
        abort_unless($advance->status === 'pending', 422, 'Only a request that is still waiting can be cancelled.');
        $advance->update(['status' => 'cancelled']);

        return response()->json(['data' => $this->present($advance), 'message' => 'Request cancelled.']);
    }

    public function approve(Request $request, SalaryAdvanceRequest $advance): JsonResponse
    {
        $employee = $this->authorizeEmployeeVisible($advance->employee_id);
        abort_if($employee->id === $request->user()->employee_id && ! $request->user()->isTenantAdmin(), 403, 'You can’t approve your own advance.');
        abort_unless($advance->status === 'pending', 422, 'This request has already been decided.');

        $tz = \App\Support\Tenancy\OrgTime::zone(app(TenantContext::class)->company());
        $now = CarbonImmutable::now($tz);
        $v = $request->validate([
            'amount' => ['sometimes', 'numeric', 'min:1', 'max:10000000'],
            'recover_months' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'start_month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'start_year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $loan = DB::transaction(function () use ($advance, $employee, $v, $now, $request) {
            $loan = $this->loans->create($employee, [
                'type' => 'advance',
                'principal' => $v['amount'] ?? $advance->amount,
                'interest_rate' => 0,
                'tenure_months' => $v['recover_months'] ?? $advance->recover_months,
                'start_month' => $v['start_month'] ?? $now->month,
                'start_year' => $v['start_year'] ?? $now->year,
                'disbursed_on' => $now->toDateString(),
                'reason' => $advance->reason,
            ], $request->user());

            $advance->update([
                'status' => 'approved', 'decided_by' => $request->user()->id, 'decided_at' => now(),
                'decision_note' => $v['note'] ?? null, 'employee_loan_id' => $loan->id,
                'amount' => $loan->principal, 'recover_months' => $loan->tenure_months,
            ]);

            return $loan;
        });

        $this->notifyEmployee($advance->fresh('employee'), true);

        return response()->json([
            'data' => $this->present($advance->fresh(['employee', 'decider'])),
            'message' => sprintf('Approved. ₹%s will be recovered in %d monthly instalment(s) of ₹%s from %s.',
                number_format((float) $loan->principal), $loan->tenure_months, number_format((float) $loan->emi),
                CarbonImmutable::create($loan->start_year, $loan->start_month, 1)->format('M Y')),
        ]);
    }

    public function reject(Request $request, SalaryAdvanceRequest $advance): JsonResponse
    {
        $this->authorizeEmployeeVisible($advance->employee_id);
        abort_unless($advance->status === 'pending', 422, 'This request has already been decided.');
        $v = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $advance->update(['status' => 'rejected', 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $v['note'] ?? null]);
        $this->notifyEmployee($advance->fresh('employee'), false);

        return response()->json(['data' => $this->present($advance->fresh(['employee', 'decider'])), 'message' => 'Request rejected.']);
    }

    private function present(SalaryAdvanceRequest $r): array
    {
        $e = $r->employee;

        return [
            'id' => $r->id,
            'employee' => $e ? ['id' => $e->id, 'name' => trim("{$e->first_name} {$e->last_name}"), 'employee_code' => $e->employee_code,
                'designation' => $e->designation?->title] : null,
            'amount' => (float) $r->amount,
            'recover_months' => $r->recover_months,
            'emi' => round((float) $r->amount / max(1, $r->recover_months), 2),
            'reason' => $r->reason,
            'status' => $r->status,
            'decision_note' => $r->decision_note,
            'decided_by' => $r->decider?->name,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'employee_loan_id' => $r->employee_loan_id,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private function notifyApprovers(SalaryAdvanceRequest $advance): void
    {
        $employee = $advance->employee;
        $name = trim("{$employee->first_name} {$employee->last_name}");
        $amount = '₹' . number_format((float) $advance->amount);
        $company = app(TenantContext::class)->company()?->name;

        // Owners hold every permission through Gate::before rather than a stored permission, so check each user.
        $approvers = User::where('is_active', true)->get()
            ->filter(fn (User $u) => $u->id !== $employee->user_id && $u->can('payroll.manage') && $u->canAccessBranch($employee->branch_id));

        foreach ($approvers as $approver) {
            $this->notifier->send($approver, new NotificationMessage(
                event: 'advance.submitted',
                title: "Salary advance request from {$name}",
                body: "{$name} asked for a salary advance of {$amount}, to repay over {$advance->recover_months} month(s)." . ($advance->reason ? " “{$advance->reason}”" : ''),
                link: '/payroll/loans',
                params: [strtok($approver->name, ' ') ?: $approver->name, $name, $amount],
                lines: array_values(array_filter(["{$name} asked for a salary advance of {$amount}, to repay over {$advance->recover_months} month(s).",
                    $advance->reason ? "Reason: {$advance->reason}" : null, 'It is waiting for your approval.'])),
                actionLabel: 'Review request',
                companyName: $company,
            ));
        }
    }

    private function notifyEmployee(SalaryAdvanceRequest $advance, bool $approved): void
    {
        $employee = $advance->employee;
        $amount = '₹' . number_format((float) $advance->amount);
        $decision = $approved ? 'approved' : 'rejected';
        $body = $approved
            ? "Your salary advance of {$amount} was approved. It will be recovered in {$advance->recover_months} monthly instalment(s) from your salary."
            : "Your salary advance request of {$amount} was not approved." . ($advance->decision_note ? " “{$advance->decision_note}”" : '');

        $this->notifier->sendToEmployee($employee, new NotificationMessage(
            event: 'advance.decided',
            title: 'Salary advance ' . $decision,
            body: $body,
            link: '/payroll/loans',
            params: [$employee->first_name, $amount, $decision],
            lines: [$body],
            actionLabel: 'View my advances',
            companyName: app(TenantContext::class)->company()?->name,
        ));
    }
}
