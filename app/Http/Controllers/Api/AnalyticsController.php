<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Leave;
use App\Support\Tenancy\OrgTime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analytics: aggregated attendance and workforce figures, computed in SQL.
 *
 * Scoping is the same as the reports: employees come from
 * Employee::visibleTo() (tenant + branch + team/self data scope), and every
 * other table is filtered with `employee_id IN (that query)`.
 */
class AnalyticsController extends Controller
{
    public const MAX_DAYS = 366;

    /** Statuses that count as a working day for rates (weekly offs / holidays don't). */
    private const WORKING = "('present','late','half_day','absent','on_leave')";

    // ── Attendance ────────────────────────────────────────────────────────

    public function attendance(Request $request): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $today = CarbonImmutable::today();
        $from = CarbonImmutable::parse($v['from'] ?? $today->startOfMonth())->startOfDay();
        $to = CarbonImmutable::parse($v['to'] ?? $today->endOfMonth())->startOfDay();
        abort_if($to->lt($from), 422, 'The end date must be on or after the start date.');
        abort_if($from->diffInDays($to) + 1 > self::MAX_DAYS, 422, 'Analysis covers up to ' . self::MAX_DAYS . ' days at a time.');
        $range = [$from->toDateString(), $to->toDateString()];

        $people = $this->people($request)->select('employees.id');
        $att = fn () => Attendance::query()
            ->join('employees as e', 'e.id', '=', 'attendance_daily.employee_id')
            ->whereIn('attendance_daily.employee_id', $people)
            ->whereBetween('attendance_daily.date', $range);

        // An absent day covered by an approved leave is leave, not absence (same rule as the report engine).
        $onLeave = "EXISTS (SELECT 1 FROM leaves l WHERE l.employee_id = attendance_daily.employee_id AND l.status = 'approved'
            AND attendance_daily.date BETWEEN l.start_date AND l.end_date)";
        $aggregates = "
            SUM(attendance_daily.status IN ('present','late')) AS present,
            SUM(attendance_daily.status = 'late' OR attendance_daily.late_by_minutes > 0) AS late,
            SUM(attendance_daily.status = 'half_day') AS half_day,
            SUM(attendance_daily.status = 'absent' AND NOT {$onLeave}) AS absent,
            SUM(attendance_daily.status = 'on_leave' OR (attendance_daily.status = 'absent' AND {$onLeave})) AS on_leave,
            SUM(attendance_daily.status IN " . self::WORKING . ') AS working,
            COALESCE(SUM(attendance_daily.overtime_minutes), 0) AS ot_minutes,
            AVG(CASE WHEN attendance_daily.late_by_minutes > 0 THEN attendance_daily.late_by_minutes END) AS avg_late';

        $totals = $att()->selectRaw($aggregates)->first();

        $daily = $att()->selectRaw("attendance_daily.date AS d, {$aggregates}")->groupBy('attendance_daily.date')->get()
            ->keyBy(fn ($r) => CarbonImmutable::parse($r->d)->toDateString());
        $trend = collect(CarbonPeriod::create($from, min($to, $today)))->map(function ($d) use ($daily) {
            $r = $daily->get($d->toDateString());

            return ['date' => $d->toDateString(), 'present' => (int) ($r->present ?? 0) - (int) ($r->late ?? 0), 'late' => (int) ($r->late ?? 0),
                'half_day' => (int) ($r->half_day ?? 0), 'absent' => (int) ($r->absent ?? 0), 'on_leave' => (int) ($r->on_leave ?? 0)];
        })->values();

        // Check-in hour in the organisation's local time.
        // shortcut: fixed UTC offset at the period start (fine for India, no DST); use CONVERT_TZ if DST zones matter.
        $offset = CarbonImmutable::parse($from->toDateString(), OrgTime::zone(app(TenantContext::class)->company()))->utcOffset();
        $late = $att()->where('attendance_daily.late_by_minutes', '>', 0)->whereNotNull('attendance_daily.check_in')
            ->selectRaw('DAYOFWEEK(attendance_daily.date) - 1 AS weekday, HOUR(DATE_ADD(attendance_daily.check_in, INTERVAL ? MINUTE)) AS hour, COUNT(*) AS n', [$offset])
            ->groupBy('weekday', 'hour')->get()
            ->map(fn ($r) => ['weekday' => (int) $r->weekday, 'hour' => (int) $r->hour, 'count' => (int) $r->n])->values();

        $groups = $att()->selectRaw("e.branch_id, e.department_id, {$aggregates}")->groupBy('e.branch_id', 'e.department_id')->get();

        $top = fn (string $condition) => $att()->whereRaw($condition)
            ->selectRaw("e.id, e.employee_code, TRIM(CONCAT(e.first_name, ' ', COALESCE(e.last_name, ''))) AS name, COUNT(*) AS days, AVG(attendance_daily.late_by_minutes) AS avg_late")
            ->groupBy('e.id', 'e.employee_code', 'e.first_name', 'e.last_name')
            ->orderByDesc('days')->orderBy('e.first_name')->limit(10)->get()
            ->map(fn ($r) => ['employee_id' => $r->id, 'employee_code' => $r->employee_code, 'name' => $r->name, 'days' => (int) $r->days, 'avg_late_minutes' => round((float) $r->avg_late)])->values();

        $leaves = Leave::query()->whereIn('leaves.employee_id', $people)->where('leaves.status', 'approved')
            ->whereBetween('leaves.start_date', $range)
            ->join('leave_types as lt', 'lt.id', '=', 'leaves.leave_type_id')
            ->selectRaw('COALESCE(SUM(CASE WHEN DATE(leaves.created_at) >= leaves.start_date THEN leaves.days END), 0) AS unplanned,
                COALESCE(SUM(CASE WHEN lt.paid = 0 THEN leaves.days END), 0) AS unpaid')->first();

        $kpis = $this->rates($totals) + [
            'avg_late_minutes' => round((float) $totals->avg_late),
            'overtime_hours' => round((int) $totals->ot_minutes / 60, 1),
            'unplanned_leave_days' => (float) $leaves->unplanned,
        ];
        $lop = ['absent_days' => (int) $totals->absent, 'half_days' => (int) $totals->half_day, 'unpaid_leave_days' => (float) $leaves->unpaid];
        $lop['total_days'] = $lop['absent_days'] + $lop['half_days'] * 0.5 + $lop['unpaid_leave_days'];

        return response()->json(['data' => [
            'period' => ['from' => $range[0], 'to' => $range[1], 'days' => $from->diffInDays($to) + 1],
            'kpis' => $kpis,
            'trend' => $trend,
            'late_heatmap' => $late,
            'by_branch' => $this->rollupBy($groups, 'branch_id', Branch::query()->pluck('name', 'id')),
            'by_department' => $this->rollupBy($groups, 'department_id', Department::query()->pluck('name', 'id')),
            'top_late' => $top("(attendance_daily.status = 'late' OR attendance_daily.late_by_minutes > 0)"),
            'top_absent' => $top("attendance_daily.status = 'absent' AND NOT {$onLeave}"),
            'lop' => $lop,
        ]]);
    }

    /** Rates from one aggregate row: attendance rate, late %, absenteeism %, OT hours, LOP days. */
    private function rates(object $r): array
    {
        $working = (int) $r->working;
        $pct = fn (float $part) => $working > 0 ? round($part / $working * 100, 1) : null;
        $attended = (int) $r->present + (int) $r->half_day;

        return [
            'working_days' => $working,
            'attendance_rate' => $pct((int) $r->present + (int) $r->half_day / 2),
            'late_pct' => $attended > 0 ? round((int) $r->late / $attended * 100, 1) : null,
            'absent_pct' => $pct((int) $r->absent),
        ];
    }

    private function rollupBy(Collection $groups, string $key, Collection $names): array
    {
        $sum = ['present', 'late', 'half_day', 'absent', 'on_leave', 'working', 'ot_minutes'];

        return $groups->groupBy($key)->map(function (Collection $rows, $id) use ($sum, $names) {
            $r = (object) collect($sum)->mapWithKeys(fn ($k) => [$k => $rows->sum(fn ($row) => (int) $row->{$k})])->all();

            return ['id' => $id ?: null, 'name' => $names[$id] ?? 'Unassigned'] + $this->rates($r) + [
                'overtime_hours' => round($r->ot_minutes / 60, 1),
                'lop_days' => $r->absent + $r->half_day * 0.5,
            ];
        })->sortBy('name')->values()->all();
    }

    // ── Employees ─────────────────────────────────────────────────────────

    public function employees(Request $request): JsonResponse
    {
        $v = $request->validate([
            'as_of' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $asOf = CarbonImmutable::parse($v['as_of'] ?? 'today')->startOfDay();
        $date = $asOf->toDateString();
        $windowStart = $asOf->subMonths(11)->startOfMonth();

        // Employed on day D: joined by D and not left before D (the last working day counts) (status 'active' when no leaving date is recorded).
        $employedOn = fn (Builder $q, string $d) => $q
            ->where(fn ($w) => $w->whereNull('employees.date_of_joining')->orWhere('employees.date_of_joining', '<=', $d))
            ->where(fn ($w) => $w->where(fn ($x) => $x->whereNull('employees.date_of_leaving')->where('employees.status', 'active'))
                ->orWhere('employees.date_of_leaving', '>=', $d));
        $active = fn () => $employedOn($this->people($request), $date);

        $months = collect(CarbonPeriod::create($windowStart, '1 month', $asOf->startOfMonth()))->map(fn ($m) => CarbonImmutable::instance($m));
        $monthEnds = $months->map(fn ($m) => $m->endOfMonth()->min($asOf)->toDateString());

        // Headcount at each month end, one query.
        $select = $monthEnds->map(fn ($d, $i) => "SUM((employees.date_of_joining IS NULL OR employees.date_of_joining <= ?)
            AND ((employees.date_of_leaving IS NULL AND employees.status = 'active') OR employees.date_of_leaving >= ?)) AS m{$i}")->implode(', ');
        $bindings = $monthEnds->flatMap(fn ($d) => [$d, $d])->all();
        $headcounts = (array) $this->people($request)->toBase()->selectRaw($select, $bindings)->first();

        $byMonth = fn (string $col) => $this->people($request)->toBase()
            ->whereBetween("employees.{$col}", [$windowStart->toDateString(), $date])
            ->selectRaw("DATE_FORMAT(employees.{$col}, '%Y-%m') AS ym, COUNT(*) AS n")->groupBy('ym')->pluck('n', 'ym');
        $joins = $byMonth('date_of_joining');
        $exits = $byMonth('date_of_leaving');

        $trend = $months->values()->map(fn ($m, $i) => [
            'month' => $m->format('Y-m'),
            'headcount' => (int) ($headcounts["m{$i}"] ?? 0),
            'joiners' => (int) ($joins[$m->format('Y-m')] ?? 0),
            'exits' => (int) ($exits[$m->format('Y-m')] ?? 0),
        ]);
        $avgHeadcount = $trend->avg('headcount');
        $exits12 = $trend->sum('exits');

        $headcount = $active()->count();
        $avgTenureMonths = $active()->whereNotNull('employees.date_of_joining')->toBase()
            ->selectRaw('AVG(TIMESTAMPDIFF(MONTH, employees.date_of_joining, ?)) AS m', [$date])->value('m');

        $breakdown = function (string $expr, array $bindings = [], ?Collection $names = null) use ($active) {
            $rows = $active()->toBase()->selectRaw("{$expr} AS k, COUNT(*) AS n", $bindings)->groupBy('k')->orderByDesc('n')->get();

            return $rows->map(fn ($r) => ['key' => $r->k, 'label' => $names ? ($names[$r->k] ?? 'Unassigned') : ($r->k ?? 'Not set'), 'count' => (int) $r->n])->values();
        };
        $age = "CASE WHEN employees.date_of_birth IS NULL THEN NULL
            WHEN TIMESTAMPDIFF(YEAR, employees.date_of_birth, ?) < 25 THEN 'Under 25'
            WHEN TIMESTAMPDIFF(YEAR, employees.date_of_birth, ?) < 35 THEN '25–34'
            WHEN TIMESTAMPDIFF(YEAR, employees.date_of_birth, ?) < 45 THEN '35–44'
            WHEN TIMESTAMPDIFF(YEAR, employees.date_of_birth, ?) < 55 THEN '45–54' ELSE '55+' END";
        $tenure = "CASE WHEN employees.date_of_joining IS NULL THEN NULL
            WHEN TIMESTAMPDIFF(MONTH, employees.date_of_joining, ?) < 6 THEN 'Under 6 months'
            WHEN TIMESTAMPDIFF(MONTH, employees.date_of_joining, ?) < 12 THEN '6–12 months'
            WHEN TIMESTAMPDIFF(MONTH, employees.date_of_joining, ?) < 36 THEN '1–3 years'
            WHEN TIMESTAMPDIFF(MONTH, employees.date_of_joining, ?) < 60 THEN '3–5 years' ELSE '5+ years' END";
        $four = [$date, $date, $date, $date];

        return response()->json(['data' => [
            'as_of' => $date,
            'window' => ['from' => $windowStart->toDateString(), 'to' => $date],
            'kpis' => [
                'headcount' => $headcount,
                'joiners' => $trend->sum('joiners'),
                'exits' => $exits12,
                'joiners_this_month' => $trend->last()['joiners'] ?? 0,
                'exits_this_month' => $trend->last()['exits'] ?? 0,
                'attrition_rate' => $avgHeadcount > 0 ? round($exits12 / $avgHeadcount * 100, 1) : null,
                'avg_tenure_years' => $avgTenureMonths === null ? null : round($avgTenureMonths / 12, 1),
            ],
            'trend' => $trend,
            'breakdowns' => [
                'department' => $breakdown('employees.department_id', [], Department::query()->pluck('name', 'id')),
                'designation' => $breakdown('employees.designation_id', [], Designation::query()->pluck('title', 'id')),
                'branch' => $breakdown('employees.branch_id', [], Branch::query()->pluck('name', 'id')),
                'gender' => $breakdown('employees.gender'),
                'employment_type' => $breakdown('employees.employment_type'),
                'age' => $breakdown($age, $four),
                'tenure' => $breakdown($tenure, $four),
            ],
            'upcoming' => $this->upcoming($active(), $asOf),
        ]]);
    }

    /** Probation endings, work anniversaries and birthdays in the 30 days from $asOf. */
    private function upcoming(Builder $active, CarbonImmutable $asOf): array
    {
        $from = $asOf->toDateString();
        $to = $asOf->addDays(30)->toDateString();
        $base = fn () => (clone $active)->toBase()->selectRaw("employees.id AS employee_id, employees.employee_code, TRIM(CONCAT(employees.first_name, ' ', COALESCE(employees.last_name, ''))) AS name");
        // Next occurrence of a yearly date on/after $from (handles the Dec→Jan wrap; 29 Feb falls on 28 Feb).
        $next = fn (string $col) => "DATE_ADD(employees.{$col}, INTERVAL (YEAR(?) - YEAR(employees.{$col}) + (DATE_FORMAT(employees.{$col}, '%m%d') < DATE_FORMAT(?, '%m%d'))) YEAR)";
        $yearly = fn (string $col) => $base()->whereNotNull("employees.{$col}")
            ->selectRaw("{$next($col)} AS on_date, YEAR(?) - YEAR(employees.{$col}) + (DATE_FORMAT(employees.{$col}, '%m%d') < DATE_FORMAT(?, '%m%d')) AS years", [$from, $from, $from, $from])
            ->whereRaw("{$next($col)} BETWEEN ? AND ?", [$from, $from, $from, $to])
            ->orderBy('on_date')->limit(50)->get();

        return [
            'probation' => $base()->whereBetween('employees.probation_end_date', [$from, $to])
                ->selectRaw('employees.probation_end_date AS on_date')->orderBy('on_date')->limit(50)->get(),
            'anniversaries' => $yearly('date_of_joining')->filter(fn ($r) => $r->years >= 1)->values(),
            'birthdays' => $yearly('date_of_birth')->map(fn ($r) => tap($r, function ($row) {
                unset($row->years); // an age is personal data; the list only needs the date
            }))->values(),
        ];
    }

    /** Employees in the user's data scope, narrowed by the branch / department filters. */
    private function people(Request $request): Builder
    {
        $branchId = $this->requestedBranchId();

        return Employee::query()->visibleTo($request->user())
            ->when($branchId, fn ($q) => $q->where('employees.branch_id', $branchId))
            ->when($request->integer('department_id'), fn ($q, $d) => $q->where('employees.department_id', $d));
    }
}
