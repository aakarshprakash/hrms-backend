<?php

namespace App\Services\Exits;

use App\Models\ApprovalFlow;
use App\Models\Employee;
use App\Models\EmployeeExit;
use App\Models\PayrollGroup;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\ApprovalWorkflowService;
use App\Services\Payroll\BonusService;
use App\Services\Payroll\PayrollLock;
use App\Support\Access\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Exit lifecycle: initiate → edit worksheet → submit ("exit" approval flow) → approved
 * (settlement posted as payroll adjustments) → closed when that run is finalized, or marked
 * paid by HR. The login stays active until the day after the last working day.
 */
class ExitWorkflow
{
    public const MODULE = 'exit';

    public function __construct(
        private readonly SettlementCalculator $calculator,
        private readonly PayrollLock $lock,
        private readonly BonusService $components,
        private readonly ApprovalWorkflowService $approvals,
    ) {
    }

    public function initiate(Employee $employee, array $data, User $by): EmployeeExit
    {
        abort_if(EmployeeExit::where('employee_id', $employee->id)->where('status', '!=', 'cancelled')->exists(), 422,
            'This employee already has an exit in progress.');

        return DB::transaction(function () use ($employee, $data, $by) {
            $exit = EmployeeExit::create([
                'employee_id' => $employee->id,
                'type' => $data['type'],
                'resignation_date' => $data['resignation_date'],
                'last_working_day' => $data['last_working_day'],
                'reason' => $data['reason'] ?? null,
                'notice_period_days' => $data['notice_period_days'] ?? (int) $employee->notice_period_days,
                'notice_action' => $data['notice_action'] ?? 'waive',
                'encashment_divisor' => $data['encashment_divisor'] ?? $this->defaultDivisor($employee),
                'status' => 'initiated',
                'previous_date_of_leaving' => $employee->date_of_leaving?->toDateString(),
                'prepared_by' => $by->id,
            ]);
            $this->setLeavingDate($employee, $exit->last_working_day->toDateString(), 'Exit initiated');
            $this->recompute($exit);

            return $exit;
        });
    }

    /** Exit details and/or worksheet lines; the worksheet is recomputed each time. */
    public function update(EmployeeExit $exit, array $data, User $by): EmployeeExit
    {
        abort_unless($exit->isEditable(), 422, 'This settlement can no longer be edited.');

        return DB::transaction(function () use ($exit, $data, $by) {
            $exit->fill(array_intersect_key($data, array_flip([
                'type', 'resignation_date', 'last_working_day', 'reason', 'notice_period_days', 'notice_action', 'encashment_divisor',
            ])));
            $exit->status = 'draft';
            $lastDayChanged = $exit->isDirty('last_working_day');
            $exit->save();
            if ($lastDayChanged) {
                $this->setLeavingDate($exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->first(), $exit->last_working_day->toDateString(), 'Exit last working day changed');
            }

            $lines = $exit->settlement['lines'] ?? [];
            if (array_key_exists('lines', $data)) {
                $lines = $this->applyEdits($exit, $lines, $data['lines'] ?? [], $by);
            }
            $this->recompute($exit, $lines);

            return $exit;
        });
    }

    public function recompute(EmployeeExit $exit, ?array $lines = null, ?CarbonImmutable $payMonth = null): array
    {
        $settlement = $this->calculator->build($exit, $lines ?? ($exit->settlement['lines'] ?? []), $payMonth);
        $exit->forceFill([
            'settlement' => $settlement,
            'net_settlement' => $settlement['totals']['net'],
            'recoverable_amount' => $settlement['totals']['recoverable'],
        ])->save();

        return $settlement;
    }

    public function submit(EmployeeExit $exit, User $by): void
    {
        abort_unless($exit->isEditable(), 422, 'This settlement has already been submitted.');
        $this->recompute($exit);
        $branchId = (int) Employee::withoutGlobalScope(BranchScope::class)->whereKey($exit->employee_id)->value('branch_id');

        // Exits default to the Branch Admin (who can finalize payroll); the flow is editable in Approval hierarchy.
        ApprovalFlow::firstOrCreate(['branch_id' => $branchId, 'module' => self::MODULE],
            ['steps_json' => [['step' => 1, 'approver_type' => Roles::BRANCH_ADMIN]]]);
        $exit->approvalActions()->where('status', 'pending')->delete();

        DB::transaction(fn () => $this->approvals->submitForApproval($exit, self::MODULE, $branchId, $by));
    }

    public function cancel(EmployeeExit $exit, User $by, ?string $reason = null): void
    {
        abort_unless($exit->isEditable() || $exit->status === 'pending', 422, 'An approved settlement can no longer be cancelled.');

        DB::transaction(function () use ($exit, $by, $reason) {
            $exit->approvalActions()->where('status', 'pending')->delete();
            $exit->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
            $employee = $exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->first();
            if ($employee && $employee->date_of_leaving?->toDateString() === $exit->last_working_day->toDateString()) {
                $this->setLeavingDate($employee, $exit->previous_date_of_leaving?->toDateString(), 'Exit cancelled');
            }
            activity('exit')->performedOn($exit)->causedBy($by)->event('cancelled')
                ->withProperties(['reason' => $reason])->log('Exit cancelled');
        });
    }

    /**
     * Pays the approved settlement: one adjustment per line in the final payroll month (or the next
     * open month when that one is finalized), and sends processed runs back to draft.
     */
    public function postToPayroll(EmployeeExit $exit, ?User $approver): void
    {
        $employee = $exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->firstOrFail();
        $lastDay = CarbonImmutable::parse($exit->last_working_day);
        $run = $this->targetRun($employee, $lastDay);
        $payMonth = CarbonImmutable::create($run->year, $run->month, 1);
        $settlement = $this->recompute($exit, null, $payMonth); // loans re-read as of the paying month; HR edits kept

        PayrollRunAdjustment::where('employee_id', $employee->id)->where('meta->exit_id', $exit->id)
            ->whereHas('payrollRun', fn ($q) => $q->withoutGlobalScope(BranchScope::class)->whereIn('status', ['draft', 'processed']))
            ->delete();

        // Never push the payslip below zero: recoveries beyond what this run pays stay "recoverable".
        $budget = $settlement['totals']['earnings'] + $settlement['totals']['final_salary_net'];
        $notPushed = 0.0;
        foreach ($settlement['lines'] as $line) {
            $amount = (float) $line['amount'];
            if ($line['side'] === 'deduction') {
                $pushed = round(max(0.0, min($amount, $budget)), 2);
                $notPushed += $amount - $pushed;
                $budget -= $pushed;
                $amount = $pushed;
            }
            if ($amount < 0.01) {
                continue;
            }
            [$name, $type, $flags] = SettlementCalculator::COMPONENTS[$line['code']];
            $component = $this->components->component($run->branch_id, $line['code'], $name,
                ['type' => $type, 'pf_applicable' => false, 'esi_applicable' => false] + $flags);
            PayrollRunAdjustment::create([
                'payroll_run_id' => $run->id,
                'employee_id' => $employee->id,
                'component_id' => $component->id,
                'amount' => $amount,
                'note' => Str::limit($line['label'] . ($line['reason'] ? " – {$line['reason']}" : ''), 250),
                'meta' => array_filter(['exit_id' => $exit->id, 'line' => $line['key'],
                    'pt_exempt' => ! empty($line['meta']['pt_exempt']) ?: null, 'loan_id' => $line['meta']['loan_id'] ?? null]),
                'created_by' => $approver?->id,
            ]);
        }
        $this->lock->markStaleFrom($employee, $payMonth->toDateString(), 'Full & final settlement approved');

        $settlement['posted'] = [
            'run_id' => $run->id, 'month' => $payMonth->format('F Y'), 'shifted' => $settlement['shifted'],
            'not_pushed' => round($notPushed, 2), 'at' => now()->toIso8601String(),
        ];
        $exit->forceFill([
            'settlement' => $settlement,
            'payroll_run_id' => $run->id,
            'approved_by' => $approver?->id,
            'approved_at' => now(),
            'recoverable_amount' => round(max($settlement['totals']['recoverable'], $notPushed), 2),
        ])->save();
        activity('exit')->performedOn($exit)->causedBy($approver)->event('posted')
            ->withProperties($settlement['posted'] + ['totals' => $settlement['totals']])
            ->log("F&F settlement added to {$payMonth->format('F Y')} payroll");
    }

    /** Closed once the paying run is finalized (or HR marks it paid): employee exited, login off. */
    public function close(EmployeeExit $exit, string $via, ?User $by): void
    {
        abort_unless($exit->status === 'approved', 422, 'Only an approved settlement can be closed.');

        DB::transaction(function () use ($exit, $via, $by) {
            $exit->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_via' => $via])->save();
            $employee = $exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->first();
            $employee?->update(['status' => 'terminated', 'date_of_leaving' => $exit->last_working_day->toDateString()]);
            $this->disableLogin($exit);
            activity('exit')->performedOn($exit)->causedBy($by)->event('closed')->withProperties(['via' => $via])->log('Exit closed');
        });
    }

    public function closeForRun(PayrollRun $run): void
    {
        EmployeeExit::where('payroll_run_id', $run->id)->where('status', 'approved')->get()
            ->each(fn (EmployeeExit $exit) => $this->close($exit, 'payroll', $run->finalized_by ? User::find($run->finalized_by) : null));
    }

    /** Signs the employee out everywhere and blocks the login. The Owner's own login is never blocked here. */
    public function disableLogin(EmployeeExit $exit): bool
    {
        $employee = $exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->first();
        $user = $employee ? User::where('employee_id', $employee->id)->orWhere('id', $employee->user_id ?? 0)->first() : null;
        if ($user && $user->is_active && ! $user->isTenantAdmin()) {
            $user->forceFill(['is_active' => false])->save();
            $user->tokens()->delete();
            activity('exit')->performedOn($exit)->event('login_disabled')->withProperties(['user_id' => $user->id])->log('Login disabled after exit');
        }
        $exit->forceFill(['login_disabled_at' => $exit->login_disabled_at ?? now()])->save();

        return (bool) $user;
    }

    public function defaultDivisor(Employee $employee): int
    {
        $divisor = (int) data_get(\App\Models\Company::find($employee->company_id)?->settings, 'exit.encashment_divisor', 26);

        return in_array($divisor, [26, 30], true) ? $divisor : 26;
    }

    /** The run that pays the settlement: the employee's run for the month, or the next open month's. */
    private function targetRun(Employee $employee, CarbonImmutable $lastDay): PayrollRun
    {
        $month = $lastDay->startOfMonth();
        for ($i = 0; $i < 12; $i++, $month = $month->addMonth()) {
            $runs = PayrollRun::withoutGlobalScope(BranchScope::class)->where('branch_id', $employee->branch_id)
                ->where('year', $month->year)->where('month', $month->month)->get();
            $run = $runs->first(fn (PayrollRun $r) => $r->scope === 'all'
                || ($r->scope === 'group' && $r->payroll_group_id === $employee->payroll_group_id)
                || ($r->scope === 'ungrouped' && ! $employee->payroll_group_id));
            abort_if($run?->status === 'processing' && ! $run->isStuck(), 409, 'Payroll is being processed right now. Try again in a minute.');

            $locked = ($run && ! $run->isEditable()) || ($i === 0 && $this->lock->lockedMonth($employee->id, $lastDay->toDateString()));
            if ($locked) {
                continue;
            }

            return $run ?? PayrollRun::create([
                'branch_id' => $employee->branch_id,
                'year' => $month->year,
                'month' => $month->month,
                'scope' => match (true) {
                    (bool) $employee->payroll_group_id => 'group',
                    PayrollGroup::withoutGlobalScope(BranchScope::class)->where('branch_id', $employee->branch_id)->where('is_active', true)->exists() => 'ungrouped',
                    default => 'all',
                },
                'payroll_group_id' => $employee->payroll_group_id,
                'notes' => 'Opened for a full & final settlement',
            ]);
        }

        abort(422, 'No open payroll month found in the next 12 months for this settlement.');
    }

    /** Leaving date drives leaver proration and leave limits; payroll already processed for it must re-run. */
    private function setLeavingDate(?Employee $employee, ?string $date, string $reason): void
    {
        if (! $employee || $employee->date_of_leaving?->toDateString() === $date) {
            return;
        }
        $from = min(array_filter([$employee->date_of_leaving?->toDateString(), $date]) ?: [now()->toDateString()]);
        $employee->update(['date_of_leaving' => $date]);
        $this->lock->markStaleFrom($employee, $from, $reason);
    }

    /**
     * Applies the client's worksheet rows: a computed line may be overridden (reason required);
     * rows without a known computed key are manual lines. Every change is audit-logged.
     */
    private function applyEdits(EmployeeExit $exit, array $current, array $rows, User $by): array
    {
        $byKey = collect($current)->keyBy('key');
        $out = $byKey->reject(fn ($l) => ! empty($l['manual']))->all(); // computed lines the client left out stay as they are
        $log = function (string $label, $from, $to, ?string $reason) use ($exit, $by) {
            activity('exit')->performedOn($exit)->causedBy($by)->event('line_changed')
                ->withProperties(compact('label', 'from', 'to', 'reason'))->log("F&F line changed: {$label}");
        };

        foreach ($rows as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $reason = trim((string) ($row['reason'] ?? '')) ?: null;
            $line = $byKey->get($row['key'] ?? '');

            if ($line && empty($line['manual'])) {
                $edited = abs($amount - (float) $line['computed']) >= 0.01;
                abort_if($edited && ! $reason, 422, "Give a reason for changing \"{$line['label']}\".");
                if (abs($amount - (float) $line['amount']) >= 0.01) {
                    $log($line['label'], (float) $line['amount'], $amount, $reason);
                }
                $out[$line['key']] = array_merge($line, ['amount' => $amount, 'edited' => $edited, 'reason' => $edited ? $reason : null]);
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));
            abort_if($label === '', 422, 'Each added line needs a description.');
            $side = ($row['side'] ?? '') === 'earning' ? 'earning' : 'deduction';
            $key = $line ? $line['key'] : 'manual:' . Str::lower(Str::random(8));
            if (! $line || abs($amount - (float) $line['amount']) >= 0.01 || $label !== $line['label']) {
                $log($label, $line ? (float) $line['amount'] : null, $amount, $reason);
            }
            $out[$key] = [
                'key' => $key, 'label' => Str::limit($label, 120), 'side' => $side, 'code' => $side === 'earning' ? 'FNF_OTHER' : 'FNF_REC',
                'amount' => $amount, 'computed' => null, 'working' => 'Entered by HR', 'edited' => false, 'reason' => $reason,
                'manual' => true, 'meta' => [],
            ];
        }

        $kept = array_keys($out);
        foreach ($byKey->filter(fn ($l) => ! empty($l['manual']) && ! in_array($l['key'], $kept, true)) as $removed) {
            $log($removed['label'], (float) $removed['amount'], null, 'Line removed');
        }

        return array_values($out);
    }
}
