<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Incentive;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\ApprovalWorkflowService;
use App\Services\Notifications\NotificationMessages;
use App\Services\Notifications\Notifier;
use App\Services\Payroll\PayrollLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monthly incentives. HR enters a month's lines for a branch in one go
 * (employee + quantity x rate, or an amount); each line goes through the
 * branch's "incentive" approval flow and payroll pays the approved ones.
 */
class IncentiveController extends Controller
{
    public function __construct(private ApprovalWorkflowService $workflow)
    {
    }

    /** GET /incentives?branch_id=&year=&month= : the month's lines plus the earning components to pick from. */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100'], 'month' => ['required', 'integer', 'min:1', 'max:12']]);
        $branchId = $this->requestedBranchId() ?? $request->user()->branch_id;
        abort_unless($branchId, 422, 'Choose a branch.');
        $this->authorizeBranch($branchId);

        $rows = Incentive::with(['employee:id,employee_code,first_name,last_name,branch_id', 'component:id,name', 'creator:id,name', 'approvalActions'])
            ->whereHas('employee', fn ($q) => $q->withoutGlobalScope(BranchScope::class)->where('branch_id', $branchId))
            ->where('year', $v['year'])->where('month', $v['month'])
            ->orderBy('id')
            ->get();

        $components = SalaryComponent::withoutGlobalScope(BranchScope::class)->where('branch_id', $branchId)
            ->where('type', 'earning')->where('is_active', true)
            ->orderByDesc('is_variable')->orderBy('name')
            ->get(['id', 'name', 'code', 'is_variable']);

        return response()->json([
            'data' => $rows->map(fn (Incentive $i) => $this->present($i, $request->user()))->values(),
            'components' => $components,
            'totals' => [
                'approved' => round((float) $rows->where('status', 'approved')->sum('amount'), 2),
                'pending' => round((float) $rows->where('status', 'pending')->sum('amount'), 2),
            ],
        ]);
    }

    /**
     * POST /incentives : { year, month, component_id, lines: [{ employee_id, quantity?, rate?, amount?, note? }] }.
     * Amount = quantity x rate when both are given; rows with no amount are skipped (blank grid rows).
     */
    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'component_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.employee_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $component = SalaryComponent::withoutGlobalScope(BranchScope::class)->whereKey($v['component_id'])->where('type', 'earning')->first();
        abort_unless($component, 422, 'Choose an earning component (e.g. Sales Incentive).');
        $this->authorizeBranch($component->branch_id, 'You are not allowed to manage payroll for this branch.');

        $employees = Employee::withoutGlobalScope(BranchScope::class)->whereIn('id', collect($v['lines'])->pluck('employee_id'))->get()->keyBy('id');
        $closed = Payslip::whereIn('employee_id', $employees->keys())
            ->whereHas('payrollRun', fn ($q) => $q->where('year', $v['year'])->where('month', $v['month'])->whereIn('status', ['finalized', 'paid']))
            ->pluck('employee_id')->all();

        $lines = [];
        foreach ($v['lines'] as $i => $line) {
            $employee = $employees->get($line['employee_id']);
            abort_unless($employee && $employee->branch_id === $component->branch_id, 422, 'Line ' . ($i + 1) . ': the employee is not in this branch.');
            $amount = isset($line['quantity'], $line['rate']) ? round($line['quantity'] * $line['rate'], 2) : (float) ($line['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            abort_if(in_array($employee->id, $closed, true), 422, "{$employee->full_name}: this month’s salary is already finalized. Add the incentive to next month.");
            $lines[] = [$employee, $line, $amount];
        }
        abort_if(empty($lines), 422, 'Enter an amount, or quantity and rate, for at least one employee.');

        $created = DB::transaction(fn () => collect($lines)->map(function ($l) use ($v, $component, $request) {
            [$employee, $line, $amount] = $l;
            $incentive = Incentive::create([
                'employee_id' => $employee->id, 'component_id' => $component->id, 'year' => $v['year'], 'month' => $v['month'],
                'quantity' => $line['quantity'] ?? null, 'rate' => $line['rate'] ?? null, 'amount' => $amount,
                'note' => $line['note'] ?? null, 'status' => 'pending', 'created_by' => $request->user()->id,
            ]);
            $this->workflow->submitForApproval($incentive, 'incentive', $employee->branch_id, $request->user(), false);

            return $incentive->fresh();
        }));
        $this->notifyApprovers($created->where('status', 'pending'), $component->name);

        $count = $created->count();
        $approved = $created->where('status', 'approved')->count();

        return response()->json([
            'message' => $approved === $count ? "{$count} incentive line(s) added and approved." : "{$count} incentive line(s) sent for approval.",
            'created' => $count,
        ], 201);
    }

    public function approve(Request $request, Incentive $incentive): JsonResponse
    {
        $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->decide($request->user(), $incentive, true, $request->input('note'));
        $presented = $this->present($incentive->fresh(['employee', 'component', 'approvalActions']), $request->user());

        return response()->json([
            'data' => $presented,
            'message' => $presented['status'] === 'approved' ? 'Approved.' : 'Approved. Now waiting for ' . ($presented['waiting_for'] ?? 'the next approver') . '.',
        ]);
    }

    public function reject(Request $request, Incentive $incentive): JsonResponse
    {
        $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->decide($request->user(), $incentive, false, $request->input('note'));

        return response()->json(['data' => $this->present($incentive->fresh(['employee', 'component', 'approvalActions']), $request->user()), 'message' => 'Rejected.']);
    }

    /** POST /incentives/approve-all { ids: [] } : approve every listed line whose current step is the caller's. */
    public function approveAll(Request $request): JsonResponse
    {
        $v = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']]);
        $user = $request->user();

        $done = 0;
        $moved = collect();
        foreach (Incentive::visibleTo($user)->whereIn('id', $v['ids'])->where('status', 'pending')->get() as $incentive) {
            $closed = app(PayrollLock::class)->lockedMonth($incentive->employee_id, sprintf('%04d-%02d-01', $incentive->year, $incentive->month));
            if (! $closed && $this->workflow->canAct($incentive, $user)) {
                $this->decide($user, $incentive, true, null, false);
                $done++;
                $moved->push($incentive->fresh(['component']));
            }
        }
        // Lines now waiting on a further step: one summary per next approver, not one per line.
        $moved->where('status', 'pending')->groupBy('component_id')
            ->each(fn (Collection $lines) => $this->notifyApprovers($lines, $lines->first()->component?->name ?? 'Incentive'));

        return response()->json(['message' => $done ? "{$done} line(s) approved." : 'None of these are waiting for you.', 'approved' => $done]);
    }

    /** Pending or rejected lines can be removed; approved ones are part of payroll. */
    public function destroy(Incentive $incentive): JsonResponse
    {
        $this->authorizeEmployeeVisible($incentive->employee_id);
        abort_if($incentive->status === 'approved', 422, 'An approved incentive is part of payroll. Ask an approver to reject it instead.');
        DB::transaction(function () use ($incentive) {
            $incentive->approvalActions()->delete();
            $incentive->delete();
        });

        return response()->json(['message' => 'Incentive line removed.']);
    }

    private function decide(User $user, Incentive $incentive, bool $approve, ?string $note, bool $notifyNext = true): void
    {
        $month = sprintf('%04d-%02d-01', $incentive->year, $incentive->month);
        if ($approve) {
            app(PayrollLock::class)->assertOpen($incentive->employee_id, $month, 'approving this incentive');
        }

        // Row lock: two approvers acting at once must not both advance the same step.
        DB::transaction(function () use ($user, $incentive, $approve, $note, $notifyNext) {
            $locked = Incentive::whereKey($incentive->id)->lockForUpdate()->firstOrFail();
            $this->workflow->authorizeApprover($locked, $user);
            $approve ? $this->workflow->approve($locked, $user, $note, $notifyNext) : $this->workflow->reject($locked, $user, $note);
        });

        if ($approve && $incentive->fresh()?->status === 'approved') {
            app(PayrollLock::class)->markStale($incentive->employee_id, $month, 'Incentive approved');
        }
    }

    /**
     * Tell each approver of the current step once: the usual message for a single line,
     * a summary for several (a 500-line month must not send 500 notifications).
     *
     * @param  Collection<int, Incentive>  $pending
     */
    private function notifyApprovers(Collection $pending, string $component): void
    {
        try {
            $byApprover = [];
            foreach ($pending as $incentive) {
                foreach ($this->workflow->designatedApprovers($incentive) as $approver) {
                    $byApprover[$approver->id] ??= ['user' => $approver, 'lines' => collect()];
                    $byApprover[$approver->id]['lines']->push($incentive);
                }
            }
            $messages = app(NotificationMessages::class);
            foreach ($byApprover as ['user' => $approver, 'lines' => $lines]) {
                app(Notifier::class)->send($approver, $lines->count() === 1
                    ? $messages->approvalNeeded($lines->first(), $approver)
                    : $messages->incentiveBatchSubmitted($approver, $lines, $component));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function present(Incentive $i, User $viewer): array
    {
        $current = $i->approvalActions->where('status', 'pending')->sortBy('step_number')->first();
        $e = $i->employee;

        return [
            'id' => $i->id,
            'employee' => $e ? ['id' => $e->id, 'name' => trim("{$e->first_name} {$e->last_name}"), 'employee_code' => $e->employee_code] : null,
            'component' => $i->component ? ['id' => $i->component->id, 'name' => $i->component->name] : null,
            'year' => $i->year,
            'month' => $i->month,
            'quantity' => $i->quantity !== null ? (float) $i->quantity : null,
            'rate' => $i->rate !== null ? (float) $i->rate : null,
            'amount' => (float) $i->amount,
            'note' => $i->note,
            'status' => $i->status,
            'waiting_for' => $current ? $this->workflow->describe($current->approver_type ?: ApprovalWorkflowService::ANY) : null,
            'can_decide' => $i->status === 'pending' && $this->workflow->canAct($i, $viewer),
            'created_by' => $i->creator?->name,
        ];
    }
}
