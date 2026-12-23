<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CoverageRule;
use App\Models\Leave;
use App\Services\Attendance\CoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Team coverage: today, the coming days, minimum-staffing rules, and leave impact. */
class CoverageController extends Controller
{
    public function __construct(private CoverageService $coverage)
    {
    }

    public function today(Request $request): JsonResponse
    {
        // "Today" in the organisation's own timezone, not the server's (UTC).
        $now = \Carbon\CarbonImmutable::now(\App\Support\Tenancy\OrgTime::zone(app(\App\Support\Tenancy\TenantContext::class)->company()));

        return response()->json(['data' => $this->coverage->today($this->requestedBranchId(), $now)]);
    }

    public function forecast(Request $request): JsonResponse
    {
        $days = min(31, max(1, $request->integer('days', 14)));

        return response()->json(['data' => $this->coverage->forecast($this->requestedBranchId(), $days)]);
    }

    public function rules(): JsonResponse
    {
        return response()->json(['data' => CoverageRule::with(['branch:id,name', 'department:id,name', 'designation:id,title'])
            ->withCount('alerts')->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $rule = CoverageRule::create($this->validated($request));

        return response()->json(['data' => $rule->load(['branch:id,name', 'department:id,name', 'designation:id,title']), 'message' => 'Coverage rule added.'], 201);
    }

    public function update(Request $request, CoverageRule $rule): JsonResponse
    {
        $rule->update($this->validated($request, $rule));

        return response()->json(['data' => $rule->fresh(['branch:id,name', 'department:id,name', 'designation:id,title']), 'message' => 'Coverage rule saved.']);
    }

    public function destroy(CoverageRule $rule): JsonResponse
    {
        $rule->delete();

        return response()->json(['data' => null, 'message' => 'Coverage rule deleted.']);
    }

    /** Days on which approving this leave leaves a team below its minimum. */
    public function leaveImpact(Leave $leave): JsonResponse
    {
        return response()->json(['data' => $this->coverage->leaveImpact($leave->loadMissing('employee'))]);
    }

    private function validated(Request $request, ?CoverageRule $editing = null): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'designation_id' => ['nullable', 'integer', 'exists:designations,id'],
            'min_present' => ['required', 'integer', 'min:1', 'max:10000'],
            'check_at' => ['required', 'date_format:H:i'],
            'notify_user_ids' => ['nullable', 'array'],
            'notify_user_ids.*' => ['integer', 'exists:users,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        abort_if(empty($v['department_id']) && empty($v['designation_id']), 422, 'Choose a department or a designation the rule covers.');
        if (! empty($v['branch_id'])) {
            $this->authorizeBranch((int) $v['branch_id']);
        }
        // One minimum per team: a second copy would double every alert and approval warning.
        $team = fn (array|CoverageRule $r) => [(int) ($r['branch_id'] ?? 0), (int) ($r['department_id'] ?? 0), (int) ($r['designation_id'] ?? 0)];
        $sameTeamAsBefore = $editing && $team($editing) === $team($v); // an edit that keeps its team is always allowed
        $duplicate = $sameTeamAsBefore ? null : CoverageRule::query()
            ->where('is_active', true)
            ->when($editing, fn ($q) => $q->whereKeyNot($editing->id))
            ->where(fn ($q) => empty($v['branch_id']) ? $q->whereNull('branch_id') : $q->where('branch_id', $v['branch_id']))
            ->where(fn ($q) => empty($v['department_id']) ? $q->whereNull('department_id') : $q->where('department_id', $v['department_id']))
            ->where(fn ($q) => empty($v['designation_id']) ? $q->whereNull('designation_id') : $q->where('designation_id', $v['designation_id']))
            ->value('name');
        abort_if($duplicate !== null, 422, "“{$duplicate}” already sets a minimum for this team. Edit it instead of adding another.");

        return $v;
    }
}
