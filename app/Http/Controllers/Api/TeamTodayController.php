<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Employee;
use App\Services\Attendance\TeamDayService;
use App\Support\Tenancy\OrgTime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The day for the people a manager / branch admin / HR may see, built for
 * the mobile app: strength (present, late, not in, on leave, off), and per
 * person their in / out times and where each punch came from (coordinates,
 * nearest work site, distance, outside the geo-fence or not).
 *
 * `summary=1` returns the counts only, for the home screen.
 */
class TeamTodayController extends Controller
{
    public function __construct(private TeamDayService $teamDay)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
            'summary' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $branchId = $this->requestedBranchId();
        $tz = OrgTime::zone(app(TenantContext::class)->company());
        $today = CarbonImmutable::now($tz)->toDateString();
        $date = $request->input('date', $today);
        abort_if($date > $today, 422, 'Pick today or an earlier day.');
        $summary = $request->boolean('summary');

        $employees = Employee::query()->visibleTo($user)
            ->where('status', 'active')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $summary, fn ($q) => $q->with(['designation:id,title', 'department:id,name', 'branch:id,name']))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'branch_id', 'department_id', 'designation_id', 'employee_code', 'first_name', 'last_name', 'weekly_off_days', 'phone']);

        ['people' => $people, 'counts' => $counts] = $this->teamDay->build($employees, $date, ! $summary);

        $branches = Branch::query()
            ->when($user->accessibleBranchIds() !== null, fn ($q) => $q->whereIn('id', $user->accessibleBranchIds()))
            ->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => [
            'date' => $date,
            'today' => $today,
            'counts' => $counts,
            'branches' => $branches,
            'people' => $summary ? null : array_values($people),
        ]]);
    }
}
