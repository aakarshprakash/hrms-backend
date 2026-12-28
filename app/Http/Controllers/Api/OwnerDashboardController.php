<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Payslip;
use App\Models\Scopes\BranchScope;
use App\Services\ApprovalWorkflowService;
use App\Support\Tenancy\OrgTime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /dashboard/owner?business_id=&branch_id=&month=YYYY-MM
 *
 * The Company Owner's comparison: per business, and per branch inside it,
 * headcount and movement, today's attendance, the month's attendance, the
 * month's salary cost (plus a 6-month gross trend per business) and pending
 * approvals. Every metric is one grouped query over the branches in scope
 * (never wider than the viewer's own branches).
 */
class OwnerDashboardController extends Controller
{
    private const TREND_MONTHS = 6;

    private const PRESENT = ['present', 'late', 'half_day'];

    public function __construct(private ApprovalWorkflowService $workflow)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'business_id' => ['nullable', 'integer']]);

        $now = CarbonImmutable::now(OrgTime::zone(app(TenantContext::class)->company()));
        $monthStart = $request->filled('month') ? CarbonImmutable::createFromFormat('!Y-m', $request->input('month'), $now->timezone) : $now->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();
        $upTo = $monthEnd->lessThan($now) ? $monthEnd : $now; // month-to-date for the current month

        $scope = $this->requestedBranchIds();
        $branches = Branch::with('business:id,name')->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))->orderBy('name')->get(['id', 'name', 'business_id']);
        $ids = $branches->pluck('id')->all();

        $metrics = [
            'headcount' => $this->headcount($ids, $monthStart, $monthEnd),
            'today' => $this->today($ids, $now->toDateString()),
            'month' => $this->month($ids, $monthStart, $upTo),
            'salary' => $this->salary($ids, $monthStart),
            'pending' => $this->pendingApprovals($ids, $now),
        ];
        $trend = $this->grossTrend($ids, $monthStart);
        $trendMonths = collect(range(self::TREND_MONTHS - 1, 0))->map(fn ($i) => $monthStart->subMonths($i)->format('Y-m'));

        // No businesses set up at all: the company itself is the one group.
        $looseName = $branches->every(fn ($b) => $b->business_id === null)
            ? (app(TenantContext::class)->company()?->name ?? 'All branches')
            : 'Branches not in a business';

        $businesses = $branches->groupBy(fn ($b) => $b->business_id ?? 0)->map(function (Collection $group) use ($metrics, $trend, $trendMonths, $looseName) {
            $rows = $group->map(fn ($b) => ['id' => $b->id, 'name' => $b->name] + $this->branchRow($b->id, $metrics))->values()->all();

            return [
                'id' => $group->first()->business_id,
                'name' => $group->first()->business?->name ?? $looseName,
                'totals' => $this->sumRows($rows),
                'trend' => $trendMonths->map(fn ($m) => ['month' => $m, 'gross' => round($group->sum(fn ($b) => $trend[$b->id][$m] ?? 0), 2)])->all(),
                'branches' => $rows,
            ];
        })->sortBy('name')->values();

        return response()->json(['data' => [
            'month' => $monthStart->format('Y-m'),
            'today' => $now->toDateString(),
            'totals' => $this->sumRows($businesses->pluck('totals')->all()),
            'businesses' => $businesses,
        ]]);
    }

    private function headcount(array $ids, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Employee::withoutGlobalScope(BranchScope::class)->whereIn('branch_id', $ids)
            ->selectRaw("branch_id,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN date_of_joining BETWEEN ? AND ? THEN 1 ELSE 0 END) AS joiners,
                SUM(CASE WHEN date_of_leaving BETWEEN ? AND ? THEN 1 ELSE 0 END) AS exits",
                [$from->toDateString(), $to->toDateString(), $from->toDateString(), $to->toDateString()])
            ->groupBy('branch_id')->get()->keyBy('branch_id');
    }

    private function today(array $ids, string $date): Collection
    {
        $present = "'" . implode("','", self::PRESENT) . "'";

        return Attendance::query()->join('employees', 'employees.id', '=', 'attendance_daily.employee_id')
            ->whereIn('employees.branch_id', $ids)->where('employees.status', 'active')
            ->whereDate('attendance_daily.date', $date)
            ->selectRaw("employees.branch_id,
                SUM(CASE WHEN attendance_daily.check_in IS NOT NULL OR attendance_daily.status IN ({$present}) THEN 1 ELSE 0 END) AS present,
                SUM(CASE WHEN attendance_daily.status = 'absent' AND attendance_daily.check_in IS NULL THEN 1 ELSE 0 END) AS absent,
                SUM(CASE WHEN attendance_daily.status = 'on_leave' THEN 1 ELSE 0 END) AS on_leave,
                SUM(CASE WHEN attendance_daily.late_by_minutes > 0 THEN 1 ELSE 0 END) AS late,
                SUM(CASE WHEN attendance_daily.check_in IS NULL AND attendance_daily.status IN ('weekly_off', 'holiday') THEN 1 ELSE 0 END) AS off")
            ->groupBy('employees.branch_id')->get()->keyBy('branch_id');
    }

    /** Attendance % = attended days (half day = 0.5) / marked working days; LOP = absent + half of half-days. */
    private function month(array $ids, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Attendance::query()->join('employees', 'employees.id', '=', 'attendance_daily.employee_id')
            ->whereIn('employees.branch_id', $ids)
            ->whereBetween('attendance_daily.date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("employees.branch_id,
                SUM(CASE WHEN attendance_daily.status IN ('present', 'late') THEN 1 WHEN attendance_daily.status = 'half_day' THEN 0.5 ELSE 0 END) AS attended_days,
                SUM(CASE WHEN attendance_daily.status IN ('present', 'late', 'half_day', 'absent', 'on_leave') THEN 1 ELSE 0 END) AS working_days,
                SUM(CASE WHEN attendance_daily.status = 'absent' THEN 1 WHEN attendance_daily.status = 'half_day' THEN 0.5 ELSE 0 END) AS lop_days,
                SUM(CASE WHEN attendance_daily.anomaly = ? THEN 1 ELSE 0 END) AS single_punch_days", [Attendance::SINGLE_PUNCH])
            ->groupBy('employees.branch_id')->get()->keyBy('branch_id');
    }

    /** The month's processed / finalized / paid payroll per branch. */
    private function salary(array $ids, CarbonImmutable $month): Collection
    {
        return Payslip::query()->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->whereIn('payroll_runs.branch_id', $ids)
            ->where('payroll_runs.year', $month->year)->where('payroll_runs.month', $month->month)
            ->whereIn('payroll_runs.status', ['processed', 'finalized', 'paid'])
            ->selectRaw('payroll_runs.branch_id,
                COALESCE(SUM(payslips.gross_pay), 0) AS gross, COALESCE(SUM(payslips.net_pay), 0) AS net,
                COALESCE(SUM(payslips.pf_employer + payslips.eps_employer), 0) AS employer_pf,
                COALESCE(SUM(payslips.esi_employer), 0) AS employer_esi,
                COALESCE(SUM(payslips.professional_tax), 0) AS pt')
            ->groupBy('payroll_runs.branch_id')->get()->keyBy('branch_id');
    }

    /** @return array<int, array<string, float>> branch_id => ['YYYY-MM' => gross] */
    private function grossTrend(array $ids, CarbonImmutable $month): array
    {
        $from = $month->subMonths(self::TREND_MONTHS - 1);

        return Payslip::query()->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->whereIn('payroll_runs.branch_id', $ids)
            ->whereIn('payroll_runs.status', ['processed', 'finalized', 'paid'])
            ->whereRaw('(payroll_runs.year * 100 + payroll_runs.month) BETWEEN ? AND ?', [$from->year * 100 + $from->month, $month->year * 100 + $month->month])
            ->selectRaw('payroll_runs.branch_id, payroll_runs.year, payroll_runs.month, SUM(payslips.gross_pay) AS gross')
            ->groupBy('payroll_runs.branch_id', 'payroll_runs.year', 'payroll_runs.month')->get()
            ->reduce(function (array $carry, $r) {
                $carry[$r->branch_id][sprintf('%04d-%02d', $r->year, $r->month)] = (float) $r->gross;

                return $carry;
            }, []);
    }

    /**
     * Pending requests per branch by type, plus the oldest one's age. Counts come from the
     * approval workflow's shared helper; the age is one MIN() per request table.
     *
     * @return array{counts: array<string, array<int, int>>, oldest: array<int, string>}
     */
    private function pendingApprovals(array $ids, CarbonImmutable $now): array
    {
        $oldest = [];
        foreach (ApprovalWorkflowService::REQUEST_CLASSES as $class) {
            $table = (new $class)->getTable();
            $class::query()->join('employees', 'employees.id', '=', "{$table}.employee_id")
                ->whereIn('employees.branch_id', $ids)->where("{$table}.status", 'pending')
                ->groupBy('employees.branch_id')
                ->selectRaw("employees.branch_id, MIN({$table}.created_at) AS oldest")
                ->get()->each(function ($r) use (&$oldest) {
                    $oldest[$r->branch_id] = min($oldest[$r->branch_id] ?? $r->oldest, $r->oldest);
                });
        }

        return [
            'counts' => $ids ? $this->workflow->pendingCountsByBranch($ids) : [],
            'oldest' => array_map(fn ($at) => (int) CarbonImmutable::parse($at)->diffInDays($now, true), $oldest),
        ];
    }

    private function branchRow(int $id, array $m): array
    {
        $h = $m['headcount'][$id] ?? null;
        $t = $m['today'][$id] ?? null;
        $mo = $m['month'][$id] ?? null;
        $s = $m['salary'][$id] ?? null;
        $active = (int) ($h->active ?? 0);
        [$present, $absent, $onLeave, $off] = [(int) ($t->present ?? 0), (int) ($t->absent ?? 0), (int) ($t->on_leave ?? 0), (int) ($t->off ?? 0)];

        $pending = collect(array_keys(ApprovalWorkflowService::REQUEST_CLASSES))
            ->mapWithKeys(fn ($type) => [$type => (int) ($m['pending']['counts'][$type][$id] ?? 0)]);

        return [
            'headcount' => ['active' => $active, 'joiners' => (int) ($h->joiners ?? 0), 'exits' => (int) ($h->exits ?? 0)],
            'today' => [
                'present' => $present, 'absent' => $absent, 'on_leave' => $onLeave, 'late' => (int) ($t->late ?? 0),
                'not_punched' => max(0, $active - $present - $absent - $onLeave - $off),
            ],
            'month' => [
                'attended_days' => (float) ($mo->attended_days ?? 0), 'working_days' => (int) ($mo->working_days ?? 0),
                'attendance_pct' => $this->pct((float) ($mo->attended_days ?? 0), (int) ($mo->working_days ?? 0)),
                'lop_days' => (float) ($mo->lop_days ?? 0), 'single_punch_days' => (int) ($mo->single_punch_days ?? 0),
            ],
            'salary' => [
                'gross' => (float) ($s->gross ?? 0), 'net' => (float) ($s->net ?? 0), 'employer_pf' => (float) ($s->employer_pf ?? 0),
                'employer_esi' => (float) ($s->employer_esi ?? 0), 'pt' => (float) ($s->pt ?? 0),
            ],
            'pending' => $pending->all() + ['total' => $pending->sum(), 'oldest_days' => $m['pending']['oldest'][$id] ?? null],
        ];
    }

    /** Totals of same-shaped rows: sums, except attendance % (recomputed) and oldest age (max). */
    private function sumRows(array $rows): array
    {
        $total = [];
        foreach ($rows as $row) {
            foreach (['headcount', 'today', 'month', 'salary', 'pending'] as $group) {
                foreach ($row[$group] as $key => $value) {
                    $total[$group][$key] = match (true) {
                        // Not max(null, 0): PHP treats them as equal and keeps the null.
                        $key === 'oldest_days' => $value === null ? ($total[$group][$key] ?? null) : max($total[$group][$key] ?? 0, $value),
                        is_int($value) => ($total[$group][$key] ?? 0) + $value, // counts stay integers
                        default => round(($total[$group][$key] ?? 0) + (float) $value, 2),
                    };
                }
            }
        }

        if (! $total) {
            return $this->branchRow(0, ['headcount' => [], 'today' => [], 'month' => [], 'salary' => [], 'pending' => ['counts' => [], 'oldest' => []]]);
        }
        $total['month']['attendance_pct'] = $this->pct($total['month']['attended_days'], (int) $total['month']['working_days']);

        return $total;
    }

    private function pct(float $attended, int $working): ?float
    {
        return $working > 0 ? round($attended / $working * 100, 1) : null;
    }
}
