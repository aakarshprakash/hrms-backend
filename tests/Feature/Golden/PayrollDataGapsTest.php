<?php

namespace Tests\Feature\Golden;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\StatutoryRule;
use App\Services\Payroll\LoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Data problems in real branches (docs/qa/PAYROLL-GOLDEN-SCENARIO.md section 7): fixed safely or shown to HR, never a silent wrong payslip. */
class PayrollDataGapsTest extends TestCase
{
    use GoldenSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGoldenCompany();
    }

    private function comp(string $branch, string $code): SalaryComponent
    {
        return SalaryComponent::withoutGlobalScopes()->where('branch_id', $this->{$branch}->id)->where('code', $code)->firstOrFail();
    }

    private function payslip(PayrollRun $run, Employee $employee): Payslip
    {
        return Payslip::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->firstOrFail();
    }

    public function test_backfill_sets_missing_codes_by_exact_name_only_when_unambiguous(): void
    {
        $xBasic = $this->comp('x', 'BASIC');
        $xHra = $this->comp('x', 'HRA');
        $yBasic = $this->comp('y', 'BASIC');
        $xBasic->forceFill(['code' => null, 'name' => '  basic salary '])->save();
        $xHra->forceFill(['code' => ''])->save();
        $conv = SalaryComponent::withoutGlobalScopes()->create(['branch_id' => $this->x->id, 'name' => 'Conveyance', 'type' => 'earning', 'calculation_type' => 'fixed']);
        $yBasic->forceFill(['code' => null])->save();
        $yDup = SalaryComponent::withoutGlobalScopes()->create(['branch_id' => $this->y->id, 'name' => 'Basic Salary', 'type' => 'earning', 'calculation_type' => 'fixed']);

        $migration = require database_path('migrations/2026_12_23_400100_backfill_salary_component_codes.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame('BASIC', $xBasic->fresh()->code);
        $this->assertSame('HRA', $xHra->fresh()->code);
        $this->assertNull($conv->fresh()->code, 'branch already has CONV');
        $this->assertNull($yBasic->fresh()->code, 'two Basic components: ambiguous');
        $this->assertNull($yDup->fresh()->code);
    }

    public function test_statutory_gaps_are_warned_and_a_duplicate_pf_line_is_not_deducted(): void
    {
        [$d] = $this->hire($this->x, 'Dee', '2026-09-01');
        $this->setGross($d, 18000, '2026-09-01'); // basic 9,000
        $pfLine = SalaryComponent::withoutGlobalScopes()->create(['branch_id' => $this->x->id, 'name' => 'PF Employee', 'type' => 'deduction', 'calculation_type' => 'fixed']);
        SalaryStructure::create(['employee_id' => $d->id, 'component_id' => $pfLine->id, 'amount' => 1080, 'effective_from' => '2026-09-01']);
        $this->punches($this->x, $d, '2026-10-01', '2026-10-31');
        $this->at('2026-11-02 10:00');

        $p = $this->payslip($this->processRun($this->x, 10), $d);
        $deductions = array_map(fn ($l) => [$l['name'], (float) $l['amount']], $p->breakdown_json['deductions']);
        $this->assertContains(['Provident Fund', 1080.0], $deductions);
        $this->assertNotContains('PF Employee', array_column($deductions, 0), 'PF taken once, by the rule');
        $this->assertContains('Salary line "PF Employee" was not deducted: PF is worked out by the branch\'s statutory rule. Remove the line from the salary.',
            $p->breakdown_json['warnings']);

        $rules = fn () => StatutoryRule::withoutGlobalScopes()->where('branch_id', $this->x->id);
        $warnings = fn () => $this->payslip($this->processRun($this->x, 10), $d)->breakdown_json['warnings'];

        $rules()->where('rule_type', 'PT')->update(['is_active' => false]);
        $this->assertContains('Kerala levies professional tax, but this branch has no PT rule, so none was deducted.', $warnings());

        $this->x->forceFill(['state' => null])->save();
        $this->company->forceFill(['state' => null])->save();
        $this->assertContains('The branch has no state set, so professional tax was not worked out. Set the state and its PT rule.', $warnings());

        $rules()->update(['is_active' => false]);
        $last = $warnings();
        $this->assertContains('No PF / ESI / PT rules are set up for this branch, so no statutory deductions were made.', $last);
        $this->assertSame(0.0, (float) $this->payslip(PayrollRun::withoutGlobalScopes()->where('branch_id', $this->x->id)->firstOrFail(), $d)->pf_employee);
    }

    public function test_from_gross_refuses_hra_as_percent_of_gross_and_changes_nothing(): void
    {
        [$e] = $this->hire($this->y, 'Eve', '2026-09-01');
        $this->comp('y', 'HRA')->forceFill(['percentage_of' => 'gross'])->save();

        $this->actingAs($this->hr, 'sanctum')->postJson("/api/employees/{$e->id}/salary/from-gross", ['monthly_gross' => 20000, 'effective_from' => '2026-09-01'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Set from monthly gross needs Basic, Conveyance and Special allowance as fixed amounts and HRA as fixed or a % of basic. Change these pay components (HRA) or enter the salary lines by hand.']);
        $this->assertSame(0, SalaryStructure::where('employee_id', $e->id)->count());
    }

    public function test_last_instalment_takes_the_rounding_remainder(): void
    {
        $this->assertSame(3333.33, LoanService::instalment(3333.33, 6666.67));
        $this->assertSame(3333.34, LoanService::instalment(3333.33, 3333.34), 'no ₹0.01 fourth instalment');
        $this->assertSame(500.0, LoanService::instalment(3333.33, 500));
    }

    public function test_tds_for_a_leaver_is_not_projected_past_the_leaving_date(): void
    {
        $basic = $this->comp('x', 'BASIC');
        foreach (['Fay' => '2026-10-31', 'Gil' => null] as $name => $leaving) {
            [$emp] = $this->hire($this->x, $name, '2026-10-01');
            $emp->forceFill(['date_of_leaving' => $leaving])->save();
            SalaryStructure::create(['employee_id' => $emp->id, 'component_id' => $basic->id, 'amount' => 300000, 'effective_from' => '2026-10-01']);
            $this->punches($this->x, $emp, '2026-10-01', '2026-10-31');
            $people[$name] = $emp;
        }
        $this->at('2026-11-02 10:00');
        $run = $this->processRun($this->x, 10);

        // Fay earns ₹3,00,000 this FY in all: under the ₹12 lakh 87A rebate, so no tax. Gil is projected at 6 x 3,00,000 = ₹18 lakh.
        $this->assertSame(0.0, (float) $this->payslip($run, $people['Fay'])->tds);
        $this->assertGreaterThan(0, (float) $this->payslip($run, $people['Gil'])->tds);
    }
}
