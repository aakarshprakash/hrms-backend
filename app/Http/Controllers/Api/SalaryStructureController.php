<?php

namespace App\Http\Controllers\Api;

use App\Models\Scopes\BranchScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\SalaryStructure;
use App\Services\Payroll\PayrollLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalaryStructureController extends Controller
{
    private function lock(): PayrollLock
    {
        return app(PayrollLock::class);
    }

    public function index(Request $request): JsonResponse
    {
        $query = SalaryStructure::with(['employee.media', 'component']);

        if ($request->filled('employee_id')) {
            // Scoped lookup: 404s for a branch admin/HR reaching across branches.
            $employee = $this->authorizeEmployeeVisible($request->integer('employee_id'));
            $this->authorize('viewSalary', $employee);
            $query->where('employee_id', $employee->id);
        } else {
            $user = $request->user();
            abort_unless($user->can('payroll.view') || $user->can('payroll.manage'), 403);
            $query->visibleTo($user);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'component_id' => 'required|exists:salary_components,id',
            'amount' => 'required|numeric|min:0',
            'effective_from' => 'required|date',
            'effective_to' => 'nullable|date|after:effective_from',
        ]);

        $employee = Employee::withoutGlobalScope(BranchScope::class)->findOrFail($validated['employee_id']);
        $this->authorize('manageSalary', $employee);

        $componentBranch = \App\Models\SalaryComponent::withoutGlobalScope(BranchScope::class)
            ->whereKey($validated['component_id'])->value('branch_id');
        abort_unless($componentBranch === $employee->branch_id, 422, 'That pay component belongs to a different branch than the employee.');

        $this->lock()->assertOpen($employee->id, $validated['effective_from'], 'a salary change');
        $structure = SalaryStructure::create($validated);
        $this->lock()->markStaleFrom($employee, $validated['effective_from'], 'Salary structure changed');

        return response()->json(['data' => $structure->load(['employee', 'component']), 'message' => 'Salary structure created.'], 201);
    }

    public function update(Request $request, SalaryStructure $structure): JsonResponse
    {
        $employee = Employee::withoutGlobalScope(BranchScope::class)->findOrFail($structure->employee_id);
        $this->authorize('manageSalary', $employee);

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0',
            'effective_from' => 'sometimes|date',
            'effective_to' => 'nullable|date',
        ]);

        $day = fn ($d) => $d === null ? null : \Carbon\CarbonImmutable::parse($d)->toDateString();
        $from = $day($validated['effective_from'] ?? $structure->effective_from);
        $to = $day(array_key_exists('effective_to', $validated) ? $validated['effective_to'] : $structure->effective_to);
        if ($to !== null && $to < $from) {
            abort(422, 'The end date can’t be before the start date.');
        }
        $overlaps = SalaryStructure::where('employee_id', $structure->employee_id)->where('component_id', $structure->component_id)
            ->whereKeyNot($structure->id)
            ->when($to !== null, fn ($q) => $q->where('effective_from', '<=', $to))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->exists();
        abort_if($overlaps, 422, 'These dates overlap another line for the same pay component. End that line first.');

        $earliest = min($from, $structure->effective_from->toDateString());
        $this->lock()->assertOpen($employee->id, $earliest, 'a salary change');
        $structure->update($validated);
        $this->lock()->markStaleFrom($employee, $earliest, 'Salary structure changed');

        return response()->json(['data' => $structure->fresh(['employee', 'component']), 'message' => 'Salary structure updated.']);
    }

    public function destroy(SalaryStructure $structure): JsonResponse
    {
        $employee = Employee::withoutGlobalScope(BranchScope::class)->findOrFail($structure->employee_id);
        $this->authorize('manageSalary', $employee);

        $this->lock()->assertOpen($employee->id, $structure->effective_from->toDateString(), 'deleting a salary line');
        $structure->delete();
        $this->lock()->markStaleFrom($employee, $structure->effective_from->toDateString(), 'Salary structure deleted');

        return response()->json(['message' => 'Salary structure deleted.']);
    }

    /**
     * POST /employees/{employee}/salary/from-gross -- restructure pay from a
     * monthly gross: Basic x%, HRA y% of basic, conveyance, and a special
     * allowance for the remainder. Current lines end the day before;
     * history is kept.
     */
    public function fromGross(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('manageSalary', $employee);

        $validated = $request->validate([
            'monthly_gross' => ['required', 'numeric', 'min:1000', 'max:10000000'],
            'effective_from' => ['required', 'date'],
            'basic_percent' => ['nullable', 'numeric', 'min:10', 'max:100'],
            'hra_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'conveyance' => ['nullable', 'numeric', 'min:0'],
        ]);

        $components = \App\Models\SalaryComponent::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $employee->branch_id)->where('is_active', true)
            ->whereIn('code', ['BASIC', 'HRA', 'CONV', 'SPL'])
            ->get(['id', 'code', 'calculation_type', 'percentage_of'])->keyBy('code');
        $codes = $components->map->id;

        abort_unless($codes->has('BASIC') && $codes->has('SPL'), 422,
            'This branch needs pay components with codes BASIC and SPL (and optionally HRA, CONV). Apply the industry template or add them in pay components.');

        $gross = (float) $validated['monthly_gross'];
        $basic = round($gross * (float) ($validated['basic_percent'] ?? 50) / 100 / 100) * 100;
        $hraPercent = $codes->has('HRA') ? (float) ($validated['hra_percent'] ?? 40) : 0.0;
        $hra = round($basic * $hraPercent / 100, 2);
        $conveyance = $codes->has('CONV') ? min((float) ($validated['conveyance'] ?? 1600), max(0, $gross - $basic - $hra)) : 0.0;
        $special = round($gross - $basic - $hra - $conveyance, 2);

        abort_if($special < 0, 422, 'Basic and HRA exceed the monthly gross -- lower the percentages.');

        // Rupee amounts must never be stored on a percentage component (₹5,000 as "5000 % of gross").
        $percentOnly = $components->filter(fn ($c, $code) => $c->calculation_type === 'percentage' && ($code !== 'HRA' || $c->percentage_of !== 'basic'));
        abort_if($percentOnly->isNotEmpty(), 422, 'Set from monthly gross needs Basic, Conveyance and Special allowance as fixed amounts and HRA as fixed or a % of basic. '
            . 'Change these pay components (' . $percentOnly->keys()->implode(', ') . ') or enter the salary lines by hand.');

        $from = \Carbon\CarbonImmutable::parse($validated['effective_from']);
        $this->lock()->assertOpen($employee->id, $from->toDateString(), 'a salary change');

        // HRA as a % of basic is stored as the percentage; as a fixed component, as rupees.
        $hraComponent = $components->get('HRA');
        $hraAmount = $hraComponent && $hraComponent->calculation_type === 'percentage' && $hraComponent->percentage_of === 'basic' ? $hraPercent : $hra;

        \Illuminate\Support\Facades\DB::transaction(function () use ($employee, $from, $codes, $basic, $hraAmount, $conveyance, $special) {
            // Close whatever is open; drop lines that would start on/after the new date.
            SalaryStructure::where('employee_id', $employee->id)->where('effective_from', '>=', $from->toDateString())->delete();
            SalaryStructure::where('employee_id', $employee->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from->toDateString()))
                ->update(['effective_to' => $from->subDay()->toDateString()]);

            foreach (['BASIC' => $basic, 'HRA' => $hraAmount, 'CONV' => $conveyance, 'SPL' => $special] as $code => $amount) {
                if ($amount > 0 && $codes->has($code)) {
                    SalaryStructure::create([
                        'employee_id' => $employee->id, 'component_id' => $codes[$code],
                        'amount' => $amount, 'effective_from' => $from->toDateString(),
                    ]);
                }
            }
        });

        $this->lock()->markStaleFrom($employee, $from->toDateString(), 'Salary restructured');

        // Bulk updates above bypass model events; record the change explicitly.
        activity('payroll')->performedOn($employee)->event('salary_restructured')
            ->withProperties(['attributes' => ['monthly_gross' => $gross, 'basic' => $basic, 'hra_percent' => $hraPercent,
                'conveyance' => $conveyance, 'special' => $special, 'effective_from' => $from->toDateString()]])
            ->log('Salary restructured');

        return response()->json([
            'data' => SalaryStructure::with('component')->where('employee_id', $employee->id)->orderByDesc('effective_from')->get(),
            'message' => 'Salary restructured from ' . $from->format('d M Y') . '.',
        ]);
    }
}
