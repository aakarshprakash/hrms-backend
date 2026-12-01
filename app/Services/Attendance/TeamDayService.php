<?php

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\RawPunch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One day for a group of employees, the way an owner thinks about it: who is
 * present (on time or late), not in yet, on leave or off -- and, optionally,
 * where each punch came from. Used by the mobile "Team" screen and the daily
 * attendance summary, so both count people the same way.
 */
class TeamDayService
{
    public function __construct(private ScheduleResolver $schedules)
    {
    }

    /**
     * @param  Collection<int, Employee>  $employees  active employees (with designation/department/branch loaded for the list)
     * @return array{people: array<int, array<string, mixed>>, counts: array<string, int>}
     */
    public function build(Collection $employees, string $date, bool $withPunches = true): array
    {
        $ids = $employees->pluck('id');
        $schedule = $this->schedules->forEmployees($employees, $date, $date);
        $rows = Attendance::whereIn('employee_id', $ids)->whereDate('date', $date)
            ->get(['employee_id', 'status', 'check_in', 'check_out', 'late_by_minutes', 'worked_minutes'])
            ->keyBy('employee_id');
        $leaves = Leave::with('leaveType:id,name,color')
            ->whereIn('employee_id', $ids)->where('status', 'approved')
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)
            ->get(['id', 'employee_id', 'leave_type_id', 'half_day_session', 'end_date'])
            ->keyBy('employee_id');

        $people = [];
        $counts = ['total' => $employees->count(), 'present' => 0, 'on_time' => 0, 'late' => 0, 'not_in' => 0, 'on_leave' => 0, 'off' => 0, 'outside' => 0];

        foreach ($employees as $e) {
            $day = $schedule[$e->id][$date] ?? null;
            $row = $rows->get($e->id);
            $leave = $leaves->get($e->id);

            $status = match (true) {
                $day?->leaveStatus === 'full' || ($leave && ! $leave->half_day_session && ! $row?->check_in) => 'on_leave',
                (bool) $row?->check_in => ($row->status === 'late' || $row->late_by_minutes) ? 'late' : 'present',
                $day !== null && ! $day->isWorkingDay() => 'off',
                default => 'not_in',
            };

            $counts[$status === 'present' ? 'on_time' : $status]++;
            if (in_array($status, ['present', 'late'], true)) {
                $counts['present']++;
            }

            $people[$e->id] = [
                'id' => $e->id,
                'name' => trim("{$e->first_name} {$e->last_name}"),
                'employee_code' => $e->employee_code,
                'branch_id' => $e->branch_id,
                // Only what the caller loaded: the counts-only callers skip these (no query per person).
                'designation' => $e->relationLoaded('designation') ? $e->designation?->title : null,
                'department' => $e->relationLoaded('department') ? $e->department?->name : null,
                'branch' => $e->relationLoaded('branch') ? $e->branch?->name : null,
                'phone' => $e->phone,
                'status' => $status,
                'off_reason' => $status === 'off' ? ($day?->holidayName ?? 'Weekly off') : null,
                'leave' => $leave ? [
                    'type' => $leave->leaveType?->name,
                    'color' => $leave->leaveType?->color,
                    'half_day_session' => $leave->half_day_session,
                    'back_on' => CarbonImmutable::parse($leave->end_date)->addDay()->toDateString(),
                ] : null,
                'check_in' => $row?->check_in?->toIso8601String(),
                'check_out' => $row?->check_out?->toIso8601String(),
                'late_by_minutes' => $row?->late_by_minutes ?: null,
                'worked_minutes' => $row?->worked_minutes ?: null,
                'outside' => false,
                'punches' => [],
            ];
        }

        // Where each punch came from (also needed for the outside-the-fence count).
        $punches = RawPunch::whereIn('employee_id', $ids)
            ->where(fn ($q) => $q->whereDate('attendance_date', $date)
                ->orWhere(fn ($w) => $w->whereNull('attendance_date')->whereDate('punched_at_local', $date)))
            ->orderBy('punched_at')
            ->get(['employee_id', 'punched_at', 'source', 'direction', 'latitude', 'longitude', 'payload']);

        foreach ($punches as $p) {
            if (! isset($people[$p->employee_id])) {
                continue;
            }
            $payload = $p->payload ?? [];
            $outside = ! empty($payload['outside_geofence']);
            $people[$p->employee_id]['outside'] = $people[$p->employee_id]['outside'] || $outside;
            if ($withPunches) {
                $people[$p->employee_id]['punches'][] = [
                    'at' => $p->punched_at?->toIso8601String(),
                    'direction' => $p->direction,
                    'source' => $p->source,
                    'latitude' => $p->latitude !== null ? (float) $p->latitude : null,
                    'longitude' => $p->longitude !== null ? (float) $p->longitude : null,
                    'site' => $payload['site'] ?? null,
                    'distance_m' => isset($payload['distance_m']) ? (int) $payload['distance_m'] : null,
                    'outside' => $outside,
                    'exempt' => ! empty($payload['geofence_exempt']),
                    'offline' => ! empty($payload['captured_offline']),
                ];
            }
        }
        $counts['outside'] = collect($people)->where('outside', true)->count();
        $counts['scheduled'] = $counts['present'] + $counts['not_in'];

        return ['people' => $people, 'counts' => $counts];
    }
}
