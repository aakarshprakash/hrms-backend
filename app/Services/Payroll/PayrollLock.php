<?php

namespace App\Services\Payroll;

use App\Models\Attendance;
use App\Models\AttendanceRegularization;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Scopes\BranchScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One place for "has payroll already used this employee's month?":
 *
 *   locked   a finalized / paid run (any branch) has a payslip for them, or the day's
 *            attendance row is locked -- changes into that month are refused (422).
 *   stale    a processed (not finalized) run covers them -- any change to an input sends
 *            it back to draft, so it has to be processed again before it can be finalized.
 */
class PayrollLock
{
    public const LOCKED = ['finalized', 'paid'];

    /** "August 2026" when $date's month is locked for this employee, else null. */
    public function lockedMonth(int $employeeId, string $date): ?string
    {
        $d = CarbonImmutable::parse($date);

        $locked = Attendance::where('employee_id', $employeeId)->whereDate('date', $d->toDateString())->whereNotNull('locked_at')->exists()
            || $this->runsFor($employeeId, $d, self::LOCKED)->isNotEmpty();

        return $locked ? $d->format('F Y') : null;
    }

    public function assertOpen(int $employeeId, string $date, string $what): void
    {
        if ($month = $this->lockedMonth($employeeId, $date)) {
            abort(422, "Payroll for {$month} is already finalized; {$what} can't change it. Reopen the payroll run first, or add an adjustment to next month's run.");
        }
    }

    /**
     * Sends every processed run that pays (or would pay) this employee for $date's month back
     * to draft. Returns how many runs were reset.
     */
    public function markStale(Employee|int $employee, string $date, string $reason = 'Payroll inputs changed'): int
    {
        $employee = $employee instanceof Employee ? $employee
            : Employee::withoutGlobalScope(BranchScope::class)->find($employee);
        if (! $employee) {
            return 0;
        }
        $d = CarbonImmutable::parse($date);

        $runs = PayrollRun::withoutGlobalScope(BranchScope::class)
            ->where('year', $d->year)->where('month', $d->month)->where('status', 'processed')
            ->where(fn ($q) => $q->whereHas('payslips', fn ($p) => $p->where('employee_id', $employee->id))
                ->orWhere(fn ($b) => $b->where('branch_id', $employee->branch_id)
                    ->where(fn ($s) => $s->where('scope', 'all')
                        ->orWhere(fn ($g) => $g->where('scope', 'group')->where('payroll_group_id', $employee->payroll_group_id))
                        ->orWhere(fn ($u) => $u->where('scope', 'ungrouped')->when($employee->payroll_group_id, fn ($x) => $x->whereRaw('1 = 0'))))))
            ->get();

        foreach ($runs as $run) {
            $run->forceFill(['status' => 'draft'])->save();
            activity('payroll')->performedOn($run)->event('stale')
                ->withProperties(['employee_id' => $employee->id, 'reason' => $reason])
                ->log("Payroll needs processing again: {$reason}");
        }

        return $runs->count();
    }

    /** markStale() for every processed run from $date's month onwards (a salary change runs forward). */
    public function markStaleFrom(Employee $employee, string $date, string $reason): int
    {
        $d = CarbonImmutable::parse($date);
        $months = PayrollRun::withoutGlobalScope(BranchScope::class)->where('status', 'processed')
            ->whereRaw('(year * 100 + month) >= ?', [$d->year * 100 + $d->month])
            ->get(['year', 'month'])->unique(fn ($r) => "{$r->year}-{$r->month}");

        return $months->sum(fn ($r) => $this->markStale($employee, sprintf('%04d-%02d-01', $r->year, $r->month), $reason));
    }

    /**
     * Requests still waiting for a decision in the run's month, for the people it pays.
     *
     * @return list<array{type: string, id: int, employee_id: int, date: string}>
     */
    public function pendingRequests(PayrollRun $run, string $start, string $end): array
    {
        $ids = Payslip::where('payroll_run_id', $run->id)->pluck('employee_id');

        $leave = Leave::whereIn('employee_id', $ids)->where('status', 'pending')
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)
            ->get(['id', 'employee_id', 'start_date'])
            ->map(fn ($l) => ['type' => 'leave', 'id' => $l->id, 'employee_id' => $l->employee_id, 'date' => $l->start_date->toDateString()]);
        $ot = OvertimeRequest::whereIn('employee_id', $ids)->where('status', 'pending')->whereBetween('date', [$start, $end])
            ->get(['id', 'employee_id', 'date'])
            ->map(fn ($o) => ['type' => 'overtime', 'id' => $o->id, 'employee_id' => $o->employee_id, 'date' => CarbonImmutable::parse($o->date)->toDateString()]);
        $reg = AttendanceRegularization::whereIn('employee_id', $ids)->where('status', 'pending')->whereBetween('date', [$start, $end])
            ->get(['id', 'employee_id', 'date'])
            ->map(fn ($r) => ['type' => 'regularization', 'id' => $r->id, 'employee_id' => $r->employee_id, 'date' => CarbonImmutable::parse($r->date)->toDateString()]);

        return $leave->concat($ot)->concat($reg)->values()->all();
    }

    private function runsFor(int $employeeId, CarbonImmutable $d, array $statuses): Collection
    {
        return PayrollRun::withoutGlobalScope(BranchScope::class)
            ->where('year', $d->year)->where('month', $d->month)->whereIn('status', $statuses)
            ->whereHas('payslips', fn ($p) => $p->where('employee_id', $employeeId))
            ->get(['id', 'status']);
    }
}
