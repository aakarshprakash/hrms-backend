<?php

namespace App\Http\Controllers\Api;

use App\Services\Payroll\PayrollLock;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Leave;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\Attendance\GeoFence;
use App\Services\Attendance\PunchRecorder;
use App\Services\AttendanceStatusResolver;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    /** How long the mobile app may hold a punch taken offline before it syncs. */
    private const OFFLINE_PUNCH_HOURS = 24;

    private const STALE_PUNCH_MESSAGE = 'This punch was taken too long ago to record. Ask for an attendance correction instead.';

    /**
     * When the punch happened. The mobile app sends `captured_at` for a punch
     * it had to queue offline; it counts from that moment (within a day, never
     * in the future) and is marked so HR can see it arrived late.
     *
     * @return array{0: ?CarbonImmutable, 1: ?array}
     */
    private function punchInstant(?string $capturedAt): array
    {
        $now = CarbonImmutable::now('UTC');
        if (! $capturedAt) {
            return [$now, null];
        }

        $at = CarbonImmutable::parse($capturedAt)->utc();
        if ($at->gt($now->addMinutes(2)) || $at->lt($now->subHours(self::OFFLINE_PUNCH_HOURS))) {
            return [null, null];
        }
        // Within a minute of now it's an ordinary live punch.
        if (abs($now->diffInSeconds($at)) <= 60) {
            return [$now, null];
        }

        return [$at, ['captured_offline' => true, 'captured_at' => $at->toIso8601String(), 'received_at' => $now->toIso8601String()]];
    }

    /**
     * Self-service punch in. Recorded as a raw punch (web / mobile / kiosk)
     * and processed through the same pipeline as device punches.
     */
    public function checkIn(Request $request, PunchRecorder $recorder, AttendanceProcessor $processor): JsonResponse
    {
        $employee = $this->actorEmployee()?->load('branch');

        if (!$employee) {
            return response()->json(['message' => 'No employee profile found for this user.'], 422);
        }

        $validated = $request->validate([
            'source' => ['nullable', 'in:web,mobile,kiosk'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'captured_at' => ['nullable', 'date'],
        ]);

        [$now, $offline] = $this->punchInstant($validated['captured_at'] ?? null);
        if ($now === null) {
            return response()->json(['message' => self::STALE_PUNCH_MESSAGE], 422);
        }
        $date = $processor->dayFor($employee, $now);
        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $date)->first();

        if ($attendance?->check_in) {
            return response()->json(['message' => 'Already checked in today.'], 422);
        }
        if ($attendance?->locked_at) {
            return response()->json(['message' => 'Attendance for this day is locked by payroll.'], 422);
        }

        [$geoError, $geo] = $this->geoCheck($employee, $validated);
        if ($geoError) {
            return response()->json(['message' => $geoError, 'code' => 'OUTSIDE_GEOFENCE'], 422);
        }

        $recorder->recordForEmployee($employee, $validated['source'] ?? 'web', $now, [
            'direction' => 'in',
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'ip_address' => $request->ip(),
            'payload' => ($offline || $geo) ? array_merge($offline ?? [], $geo) : null,
        ]);
        $processor->processEmployee($employee, $date, $date);

        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $date)->first();
        $holiday = Holiday::where('branch_id', $employee->branch_id)->whereDate('date', $date)->first();

        $message = match (true) {
            (bool) $holiday => "Checked in on a holiday: {$holiday->name}. This has been recorded.",
            (bool) $attendance?->is_weekly_off => 'Checked in on your weekly off. This has been recorded.',
            $attendance?->status === 'late' => "Checked in successfully — {$attendance->late_by_minutes} min late.",
            default => 'Checked in successfully.',
        };

        return response()->json([
            'data'    => $attendance,
            'message' => $message,
            'holiday' => $holiday ? ['name' => $holiday->name, 'date' => $date] : null,
        ]);
    }

    public function checkOut(Request $request, PunchRecorder $recorder, AttendanceProcessor $processor): JsonResponse
    {
        $employee = $this->actorEmployee()?->load('branch');

        if (!$employee) {
            return response()->json(['message' => 'No employee profile found for this user.'], 422);
        }

        $validated = $request->validate([
            'source' => ['nullable', 'in:web,mobile,kiosk'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'captured_at' => ['nullable', 'date'],
        ]);

        [$now, $offline] = $this->punchInstant($validated['captured_at'] ?? null);
        if ($now === null) {
            return response()->json(['message' => self::STALE_PUNCH_MESSAGE], 422);
        }
        $date = $processor->dayFor($employee, $now);
        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $date)->first();

        if (!$attendance || !$attendance->check_in) {
            return response()->json(['message' => 'No check-in found for today.'], 422);
        }

        if ($attendance->check_out) {
            return response()->json(['message' => 'Already checked out today.'], 422);
        }

        // The processor reads an out-punch this close to the in-punch as a double tap.
        if ($attendance->check_in && $now->lt(CarbonImmutable::instance($attendance->check_in)->addMinutes(2))) {
            return response()->json(['message' => 'You checked in less than 2 minutes ago. Wait a moment before checking out.'], 422);
        }

        [$geoError, $geo] = $this->geoCheck($employee, $validated);
        if ($geoError) {
            return response()->json(['message' => $geoError, 'code' => 'OUTSIDE_GEOFENCE'], 422);
        }

        $recorder->recordForEmployee($employee, $validated['source'] ?? 'web', $now, [
            'direction' => 'out',
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'ip_address' => $request->ip(),
            'payload' => ($offline || $geo) ? array_merge($offline ?? [], $geo) : null,
        ]);
        $processor->processEmployee($employee, $date, $date);

        return response()->json([
            'data' => $attendance->fresh(),
            'message' => 'Checked out successfully.',
        ]);
    }

    /**
     * The branch geo-fence for a web / mobile punch (kiosks and devices are
     * on the premises by definition): [refusal message or null, punch payload].
     */
    private function geoCheck(Employee $employee, array $validated): array
    {
        if (($validated['source'] ?? 'web') === 'kiosk' || ! $employee->branch) {
            return [null, []];
        }

        return app(GeoFence::class)->checkPunch(
            $employee,
            isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            isset($validated['longitude']) ? (float) $validated['longitude'] : null,
            isset($validated['accuracy']) ? (float) $validated['accuracy'] : null,
            ! empty($validated['captured_at']) && abs(now()->diffInSeconds(\Carbon\Carbon::parse($validated['captured_at']))) > 60,
        );
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Attendance::with(['employee.media', 'leaveConversion.leaveType'])->visibleTo($user);

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        if ($branchId = $this->requestedBranchId()) {
            $query->whereHas('employee', fn ($q) => $q->where('branch_id', $branchId));
        }

        if ($request->filled('date')) {
            $query->whereDate('date', $request->date('date'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('month') && $request->filled('year')) {
            $query->whereMonth('date', $request->integer('month'))
                ->whereYear('date', $request->integer('year'));
        } elseif ($request->filled('year')) {
            $query->whereYear('date', $request->integer('year'));
        }

        $paginator = $query->orderBy('date', 'desc')->paginate(min(max($request->integer('per_page', 30), 1), 100));
        $items     = $paginator->items();

        // Annotate each attendance record with holiday info
        if (!empty($items)) {
            $dates      = array_map(fn($a) => $a->date instanceof Carbon ? $a->date->toDateString() : $a->date, $items);
            $branchIds  = array_unique(array_filter(array_map(fn($a) => $a->employee?->branch_id ?? null, $items)));
            $holidayMap = [];

            if (!empty($branchIds)) {
                Holiday::whereIn('branch_id', $branchIds)
                    ->whereIn(DB::raw('DATE(date)'), $dates)
                    ->get()
                    ->each(function ($h) use (&$holidayMap) {
                        $holidayMap[$h->date->toDateString()] = $h->name;
                    });
            }

            foreach ($items as $att) {
                $dateKey = $att->date instanceof Carbon ? $att->date->toDateString() : $att->date;
                $att->is_holiday    = isset($holidayMap[$dateKey]);
                $att->holiday_name  = $holidayMap[$dateKey] ?? null;
            }
        }

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
            'message' => 'Attendances retrieved successfully.',
        ]);
    }

    public function show(Attendance $attendance): JsonResponse
    {
        $this->authorizeEmployeeVisible($attendance->employee_id);

        $attendance->load('employee');

        return response()->json(['data' => $attendance, 'message' => 'Attendance retrieved successfully.']);
    }

    /**
     * Roster view for a single day: every active employee with their attendance
     * record (or null), so HR can mark attendance manually. API-based device
     * sync feeds the same records.
     */
    public function daySummary(Request $request): JsonResponse
    {
        $request->validate(['date' => ['required', 'date']]);

        $date = Carbon::parse($request->input('date'))->toDateString();
        $branchId = $this->requestedBranchId();

        $employees = Employee::with(['department:id,name', 'designation:id,title', 'media'])
            ->visibleTo($request->user())
            ->where('status', 'active')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('department_id'), fn ($q) => $q->where('department_id', $request->integer('department_id')))
            ->orderBy('first_name')
            ->get();

        $attendances = Attendance::whereDate('date', $date)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->get()
            ->keyBy('employee_id');

        $onLeave = Leave::where('status', 'approved')
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->pluck('employee_id')
            ->all();

        $rows = $employees->map(function ($emp) use ($attendances, $onLeave) {
            return [
                'employee' => [
                    'id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'name' => $emp->full_name,
                    'avatar_url' => $emp->avatar_url,
                    'department' => $emp->department?->name,
                    'designation' => $emp->designation?->title,
                ],
                'attendance' => $attendances->get($emp->id),
                'on_approved_leave' => in_array($emp->id, $onLeave, true),
            ];
        });

        $counts = [
            'total' => $employees->count(),
            'present' => $rows->filter(fn ($r) => in_array($r['attendance']?->status, ['present', 'late'], true))->count(),
            'late' => $rows->filter(fn ($r) => $r['attendance']?->status === 'late')->count(),
            'absent' => $rows->filter(fn ($r) => $r['attendance']?->status === 'absent')->count(),
            'half_day' => $rows->filter(fn ($r) => $r['attendance']?->status === 'half_day')->count(),
            'on_leave' => count($onLeave),
            'unmarked' => $rows->filter(fn ($r) => $r['attendance'] === null && ! $r['on_approved_leave'])->count(),
        ];

        return response()->json([
            'data' => ['date' => $date, 'rows' => $rows->values(), 'counts' => $counts],
            'message' => 'Day summary retrieved successfully.',
        ]);
    }

    /**
     * Manual attendance entry by HR/admin: create or update the record for an
     * employee on a given date.
     */
    public function manualUpsert(Request $request, AttendanceStatusResolver $resolver): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'date' => ['required', 'date', 'before_or_equal:' . now()->addDay()->toDateString()],
            'status' => ['required', 'in:present,absent,half_day,late,on_leave'],
            'check_in' => ['nullable', 'date_format:H:i'],
            'check_out' => ['nullable', 'date_format:H:i'],
        ]);

        $employee = $this->authorizeEmployeeVisible($validated['employee_id'])->load('branch');
        $this->authorizeBranch($employee->branch_id);

        // Nobody below the tenant admin edits their own attendance.
        abort_if($employee->id === $user->employee_id && ! $user->isTenantAdmin(), 403,
            'You cannot edit your own attendance. Submit a regularization request instead.');

        $date = Carbon::parse($validated['date'])->toDateString();

        // A month payroll has finalized is closed: reports must keep matching the payslips.
        app(PayrollLock::class)->assertOpen($employee->id, $date, 'a manual attendance edit');

        // "On leave" by hand would be paid leave with no balance used and no approval:
        // only allowed where an approved leave already covers the day.
        if ($validated['status'] === 'on_leave') {
            $covered = \App\Models\Leave::where('employee_id', $employee->id)->where('status', 'approved')
                ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->exists();
            abort_unless($covered, 422, 'No approved leave covers this day. Apply leave for the employee (Leave → apply on behalf) so it is approved and taken from their balance.');
        }

        // HR types check-in/out in the employee's branch's local wall-clock
        // time, not the app's UTC — parse as that zone, then convert to UTC
        // so it's the actual value Eloquent writes to the database.
        $timezone = $employee->branch?->timezone ?: 'UTC';
        $checkIn = isset($validated['check_in']) ? Carbon::parse("{$date} {$validated['check_in']}", $timezone)->utc() : null;
        $checkOut = isset($validated['check_out']) ? Carbon::parse("{$date} {$validated['check_out']}", $timezone)->utc() : null;

        // HR's chosen status is authoritative (they may be recording an
        // approved exception) — but the shift/lateness/worked-time figures
        // are still computed so reports stay consistent with automatic entries.
        $resolved = $resolver->resolve($employee, $date, $checkIn, $checkOut);

        $attendance = Attendance::updateOrCreate(
            ['employee_id' => $employee->id, 'date' => $date],
            [
                'status' => $validated['status'],
                'source' => 'manual',
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'shift_id' => $resolved['shift_id'],
                'late_by_minutes' => $resolved['late_by_minutes'],
                'early_by_minutes' => $resolved['early_by_minutes'],
                'worked_minutes' => $resolved['worked_minutes'],
                // Recomputed so adding the out-time by hand clears a stale single-punch flag.
                'anomaly' => $checkIn && ! $checkOut ? Attendance::SINGLE_PUNCH : null,
            ]
        );

        app(PayrollLock::class)->markStale($employee, $date, 'Attendance edited by hand');

        return response()->json([
            'data' => $attendance->fresh('employee'),
            'message' => 'Attendance saved.',
        ]);
    }

}
