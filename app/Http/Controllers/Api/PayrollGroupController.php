<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollGroup;
use App\Models\PayrollRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Payroll groups: split a branch's employees into groups that are paid in their own runs
 * (Office staff on the 1st, Workshop on the 5th, Drivers weekly...). An employee is in at
 * most one group, of their own branch.
 */
class PayrollGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $branchId = $this->requestedBranchId();
        $groups = PayrollGroup::with('branch:id,name')
            ->withCount(['employees' => fn ($q) => $q->where('status', 'active')])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $request->boolean('with_archived'), fn ($q) => $q->where('is_active', true))
            ->orderBy('branch_id')->orderBy('name')
            ->get();

        // The latest run of each group, to show where it stands.
        $latest = PayrollRun::whereIn('payroll_group_id', $groups->pluck('id'))
            ->orderByDesc('year')->orderByDesc('month')->get(['id', 'payroll_group_id', 'month', 'year', 'status', 'totals'])
            ->unique('payroll_group_id')->keyBy('payroll_group_id');

        // How many active employees of each branch are in no group (they need a "not in a group" run or a group).
        $ungrouped = Employee::query()->where('status', 'active')->whereNull('payroll_group_id')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('branch_id, COUNT(*) as n')->groupBy('branch_id')->pluck('n', 'branch_id');

        return response()->json([
            'data' => $groups->map(fn (PayrollGroup $g) => $g->toArray() + [
                'latest_run' => ($r = $latest->get($g->id)) ? [
                    'id' => $r->id, 'month' => $r->month, 'year' => $r->year, 'status' => $r->status, 'net' => $r->totals['net'] ?? null,
                ] : null,
            ])->values(),
            'ungrouped' => $ungrouped,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = $this->validated($request);
        $this->authorizeBranch((int) $v['branch_id']);
        $group = PayrollGroup::create($v);

        return response()->json(['data' => $group->load('branch:id,name')->loadCount('employees'), 'message' => 'Payroll group created.'], 201);
    }

    public function update(Request $request, PayrollGroup $group): JsonResponse
    {
        $this->authorizeBranch($group->branch_id);
        $v = $this->validated($request, $group);
        abort_if(isset($v['branch_id']) && (int) $v['branch_id'] !== $group->branch_id && $group->employees()->exists(), 422,
            'Move this group’s employees out before changing its branch.');
        $group->update($v);

        return response()->json(['data' => $group->fresh('branch:id,name')->loadCount('employees'), 'message' => 'Payroll group saved.']);
    }

    /** A group that has been paid keeps its history: archive it instead (is_active = false). */
    public function destroy(PayrollGroup $group): JsonResponse
    {
        $this->authorizeBranch($group->branch_id);
        abort_if($group->runs()->exists(), 422, 'This group has payroll runs, so it can’t be deleted. Archive it instead.');

        Employee::where('payroll_group_id', $group->id)->update(['payroll_group_id' => null]);
        $group->delete();

        return response()->json(['data' => null, 'message' => 'Payroll group deleted. Its employees are now in no group.']);
    }

    /**
     * Put employees in the group (moving them out of any other group), by id or a whole
     * department of the group's branch.
     */
    public function addMembers(Request $request, PayrollGroup $group): JsonResponse
    {
        $this->authorizeBranch($group->branch_id);
        $v = $request->validate([
            'employee_ids' => ['required_without:department_id', 'array', 'max:2000'],
            'employee_ids.*' => ['integer'],
            'department_id' => ['nullable', 'integer'],
        ]);

        $query = Employee::query()->where('branch_id', $group->branch_id)->where('status', 'active');
        $query = ! empty($v['department_id'])
            ? $query->where('department_id', $v['department_id'])
            : $query->whereIn('id', $v['employee_ids']);
        $ids = $query->pluck('id');

        if (! empty($v['employee_ids'])) {
            abort_if($ids->count() < count(array_unique($v['employee_ids'])), 422,
                'Only active employees of ' . ($group->branch?->name ?? 'this branch') . ' can join this group.');
        }

        $moved = Employee::whereIn('id', $ids)->whereNotNull('payroll_group_id')->where('payroll_group_id', '!=', $group->id)->count();
        Employee::whereIn('id', $ids)->update(['payroll_group_id' => $group->id]);

        return response()->json([
            'data' => ['added' => $ids->count(), 'moved' => $moved],
            'message' => $ids->count() . ' employee(s) in ' . $group->name . ($moved ? " ({$moved} moved from another group)." : '.'),
        ]);
    }

    public function removeMembers(Request $request, PayrollGroup $group): JsonResponse
    {
        $this->authorizeBranch($group->branch_id);
        $v = $request->validate(['employee_ids' => ['required', 'array', 'max:2000'], 'employee_ids.*' => ['integer']]);
        $removed = Employee::where('payroll_group_id', $group->id)->whereIn('id', $v['employee_ids'])->update(['payroll_group_id' => null]);

        return response()->json(['data' => ['removed' => $removed], 'message' => "{$removed} employee(s) removed from {$group->name}."]);
    }

    /** The group's members (for the members panel). */
    public function members(PayrollGroup $group): JsonResponse
    {
        $members = Employee::with(['department:id,name', 'designation:id,title'])
            ->where('payroll_group_id', $group->id)->where('status', 'active')->orderBy('first_name')
            ->get(['id', 'employee_code', 'first_name', 'last_name', 'department_id', 'designation_id', 'branch_id'])
            ->map(fn (Employee $e) => [
                'id' => $e->id, 'employee_code' => $e->employee_code, 'name' => $e->full_name,
                'department' => $e->department?->name, 'designation' => $e->designation?->title,
            ]);

        return response()->json(['data' => $members]);
    }

    private function validated(Request $request, ?PayrollGroup $group = null): array
    {
        $branchId = (int) $request->input('branch_id', $group?->branch_id);

        return $request->validate([
            'branch_id' => [$group ? 'sometimes' : 'required', 'integer', 'exists:branches,id'],
            'name' => [$group ? 'sometimes' : 'required', 'string', 'max:100',
                Rule::unique('payroll_groups', 'name')->where('branch_id', $branchId)->ignore($group?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
