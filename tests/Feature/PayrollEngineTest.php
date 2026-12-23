<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Branch;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\StatutoryRule;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\Payroll\PayrollEngine;
use App\Services\Payroll\PayslipPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Attendance-linked pay, statutory deductions and the payroll run lifecycle.
 */
class PayrollEngineTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private array $components = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->makeBranch($this->makeCompany('Engine Motors'));
        $this->branch->update(['payroll_days_in_month' => 30, 'state' => 'Karnataka']);
        $this->branch->update(['attendance_settings' => array_merge($this->branch->attendance_settings ?? [], ['missing_day_policy' => 'paid'])]); // not about attendance gaps: unrecorded days are paid

        $c = fn (array $a) => SalaryComponent::create(['branch_id' => $this->branch->id] + $a);
        $this->components = [
            'basic' => $c(['name' => 'Basic', 'code' => 'BASIC', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true, 'pf_applicable' => true]),
            'hra' => $c(['name' => 'HRA', 'code' => 'HRA', 'type' => 'earning', 'calculation_type' => 'percentage', 'percentage_of' => 'basic']),
            'special' => $c(['name' => 'Special Allowance', 'code' => 'SPL', 'type' => 'earning', 'calculation_type' => 'fixed']),
            'incentive' => $c(['name' => 'Sales Incentive', 'code' => 'INC', 'type' => 'earning', 'calculation_type' => 'fixed', 'prorate' => false, 'is_variable' => true]),
        ];

        foreach (['PF' => config('statutory.pf'), 'ESI' => config('statutory.esi'), 'PT' => ['state' => 'Karnataka'], 'TAX' => ['mode' => 'income_tax']] as $type => $config) {
            StatutoryRule::create(['branch_id' => $this->branch->id, 'rule_type' => $type, 'config_json' => $config, 'is_active' => true, 'country' => 'IN']);
        }
    }

    private function employeeWithSalary(array $amounts, array $attrs = [])
    {
        $employee = $this->makeUser('employee', $this->branch, true, array_merge(['date_of_joining' => '2025-01-01'], $attrs))['employee'];
        foreach ($amounts as $key => $amount) {
            SalaryStructure::create(['employee_id' => $employee->id, 'component_id' => $this->components[$key]->id, 'amount' => $amount, 'effective_from' => '2025-01-01']);
        }

        return $employee->fresh('branch');
    }

    private function makeRun(int $month = 6): PayrollRun
    {
        return PayrollRun::create(['branch_id' => $this->branch->id, 'month' => $month, 'year' => 2026]);
    }

    public function test_absences_prorate_earnings_and_statutory_follows_earned_wages(): void
    {
        $emp = $this->employeeWithSalary(['basic' => 20000, 'hra' => 40, 'special' => 5000, 'incentive' => 3000]);

        foreach (['2026-06-10' => 'absent', '2026-06-11' => 'absent', '2026-06-12' => 'half_day'] as $date => $status) {
            Attendance::create(['employee_id' => $emp->id, 'date' => $date, 'status' => $status, 'source' => 'system']);
        }

        $r = app(PayrollEngine::class)->compute($emp, $this->makeRun());

        $this->assertEquals(2.5, $r['lop_days']);
        $this->assertEquals(27.5, $r['payable_days']);

        $earned = collect($r['breakdown_json']['earnings'])->keyBy('code');
        $this->assertEqualsWithDelta(18333.33, $earned['BASIC']['earned'], 0.01);   // 20,000 x 27.5/30
        $this->assertEqualsWithDelta(7333.33, $earned['HRA']['earned'], 0.01);      // 40% of basic, pro-rated
        $this->assertEqualsWithDelta(4583.33, $earned['SPL']['earned'], 0.01);
        $this->assertEquals(3000, $earned['INC']['earned']);                        // variable: not pro-rated
        $this->assertEqualsWithDelta(33249.99, $r['gross_pay'], 0.02);

        $this->assertEquals(1800, $r['pf_employee']);        // 12% of min(18,333, 15,000)
        $this->assertEquals(0, $r['esi_employee']);          // fixed wage 33,000 > 21,000: not covered
        $this->assertEquals(200, $r['professional_tax']);    // Karnataka, >= 25,000
        $this->assertEquals(0, $r['tds']);                   // well under the rebate limit
        $this->assertEqualsWithDelta($r['gross_pay'] - 2000, $r['net_pay'], 0.01);
        $this->assertEqualsWithDelta($r['gross_pay'] + 550 + 1250 + 75 + 75, $r['employer_cost'], 0.01);
    }

    public function test_esi_applies_to_lower_wages(): void
    {
        $emp = $this->employeeWithSalary(['basic' => 12000, 'special' => 4000]);

        $r = app(PayrollEngine::class)->compute($emp, $this->makeRun());

        $this->assertEquals(120, $r['esi_employee']);   // 0.75% of 16,000
        $this->assertEquals(520, $r['esi_employer']);   // 3.25% of 16,000
        $this->assertEquals(0, $r['professional_tax']); // below Karnataka threshold
    }

    public function test_mid_month_joiner_is_paid_for_days_employed(): void
    {
        $emp = $this->employeeWithSalary(['basic' => 30000], ['date_of_joining' => '2026-06-16']);

        $r = app(PayrollEngine::class)->compute($emp, $this->makeRun());

        $this->assertEquals(15, $r['payable_days']);
        $this->assertEqualsWithDelta(15000, $r['gross_pay'], 0.01);
    }

    public function test_days_before_joining_are_prorated_not_loss_of_pay(): void
    {
        // Joins 21 June (10 of 30 days), absent on the 22nd.
        $emp = $this->employeeWithSalary(['basic' => 30000, 'special' => 6000], ['date_of_joining' => '2026-06-21']);
        Attendance::create(['employee_id' => $emp->id, 'date' => '2026-06-22', 'status' => 'absent', 'source' => 'system']);
        $run = $this->makeRun();

        $r = app(PayrollEngine::class)->compute($emp, $run);

        $this->assertEquals(1, $r['lop_days']);
        $this->assertEquals(9, $r['payable_days']);
        $this->assertEqualsWithDelta(10800, $r['gross_pay'], 0.01);           // 36,000 x 9/30: unchanged by the display fix
        $this->assertEquals(1080, $r['pf_employee']);                          // 12% of earned basic 9,000
        $this->assertEqualsWithDelta(9720, $r['net_pay'], 0.01);
        $earned = collect($r['breakdown_json']['earnings'])->keyBy('code');
        $this->assertEquals(30000, $earned['BASIC']['monthly']);
        $this->assertEquals(10000, $earned['BASIC']['rate']);                 // for the 10 days employed
        $this->assertEquals(1200, $r['breakdown_json']['totals']['lop']);      // 1 day of 36,000 / 30

        $payslip = Payslip::create(['payroll_run_id' => $run->id, 'employee_id' => $emp->id] + array_diff_key($r, ['warnings' => true]));
        $p = app(PayslipPresenter::class)->present($payslip);
        $this->assertSame([['Basic', 10000.0], ['Special Allowance', 2000.0]], array_map(fn ($e) => [$e['name'], $e['amount']], $p['earnings']));
        $this->assertEquals(12000, $p['gross']);
        $this->assertSame('Loss of pay (1 day)', $p['deductions'][0]['name']);
        $this->assertEquals(1200, $p['deductions'][0]['amount']);
        $this->assertEqualsWithDelta(9720, $p['net'], 0.01);
        $this->assertEqualsWithDelta($p['gross'] - $p['total_deductions'], $p['net'], 0.01);
    }

    public function test_full_month_employee_rate_is_the_monthly_salary(): void
    {
        $emp = $this->employeeWithSalary(['basic' => 30000]);
        Attendance::create(['employee_id' => $emp->id, 'date' => '2026-06-10', 'status' => 'absent', 'source' => 'system']);

        $r = app(PayrollEngine::class)->compute($emp, $this->makeRun());

        $basic = collect($r['breakdown_json']['earnings'])->firstWhere('code', 'BASIC');
        $this->assertEquals(30000, $basic['rate']);
        $this->assertEqualsWithDelta(29000, $r['gross_pay'], 0.01);
        $this->assertEquals(1000, $r['breakdown_json']['totals']['lop']);
    }

    public function test_salary_revised_mid_month_is_paid_by_effective_date(): void
    {
        // A joiner on 21 June at 12,500 for that day, revised to 15,000 from the 22nd.
        $joiner = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2026-06-21'])['employee'];
        SalaryStructure::create(['employee_id' => $joiner->id, 'component_id' => $this->components['basic']->id, 'amount' => 12500, 'effective_from' => '2026-06-21', 'effective_to' => '2026-06-21']);
        SalaryStructure::create(['employee_id' => $joiner->id, 'component_id' => $this->components['basic']->id, 'amount' => 15000, 'effective_from' => '2026-06-22']);
        // A full-month employee revised from 20,000 to 26,000 on the 16th.
        $staff = $this->employeeWithSalary([]);
        SalaryStructure::create(['employee_id' => $staff->id, 'component_id' => $this->components['basic']->id, 'amount' => 20000, 'effective_from' => '2025-01-01', 'effective_to' => '2026-06-15']);
        SalaryStructure::create(['employee_id' => $staff->id, 'component_id' => $this->components['basic']->id, 'amount' => 26000, 'effective_from' => '2026-06-16']);
        $run = $this->makeRun();

        $j = app(PayrollEngine::class)->compute($joiner->fresh('branch'), $run);
        $basic = collect($j['breakdown_json']['earnings'])->firstWhere('code', 'BASIC');
        $this->assertEquals(14750, $basic['monthly']);                          // (12,500 x 1 + 15,000 x 9) / 10 days employed
        $this->assertEqualsWithDelta(4916.67, $j['gross_pay'], 0.01);           // 12,500/30 + 15,000/30 x 9
        $this->assertEqualsWithDelta(4916.67, $basic['rate'], 0.01);
        $this->assertEquals(0, $j['breakdown_json']['totals']['lop']);          // no absences: no loss of pay

        $s = app(PayrollEngine::class)->compute($staff->fresh('branch'), $run);
        $this->assertEqualsWithDelta(23000, $s['gross_pay'], 0.01);             // 15 days each
    }

    public function test_legacy_custom_tax_slabs_keep_their_original_result(): void
    {
        StatutoryRule::where('rule_type', 'TAX')->update(['config_json' => json_encode(['slabs' => [
            ['up_to' => 250000, 'rate' => 0], ['up_to' => 500000, 'rate' => 5], ['up_to' => 1000000, 'rate' => 20],
        ]])]);
        $emp = $this->employeeWithSalary(['basic' => 50000]);

        $r = app(PayrollEngine::class)->compute($emp, $this->makeRun());

        // Annualised 6L: 12,500 + 20% of 1L = 32,500 / 12
        $this->assertEqualsWithDelta(2708.33, $r['tds'], 0.01);
    }

    public function test_full_lifecycle_with_maker_checker_publication_and_attendance_lock(): void
    {
        ['user' => $hr] = $this->makeUser('hr', $this->branch);
        ['user' => $admin] = $this->makeUser('branch_admin', $this->branch, false);
        ['user' => $staff, 'employee' => $emp] = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2025-01-01']);
        SalaryStructure::create(['employee_id' => $emp->id, 'component_id' => $this->components['basic']->id, 'amount' => 25000, 'effective_from' => '2025-01-01']);
        Attendance::create(['employee_id' => $emp->id, 'date' => '2026-06-05', 'status' => 'absent', 'source' => 'system']);

        $runId = $this->actingAs($hr, 'sanctum')
            ->postJson('/api/payroll-runs', ['branch_id' => $this->branch->id, 'month' => 6, 'year' => 2026])
            ->assertCreated()->json('data.id');

        $this->actingAs($hr, 'sanctum')->getJson("/api/payroll-runs/{$runId}/preview")->assertOk()
            ->assertJsonPath('data.totals.employees', 2); // HR + staff (the branch admin has no employee record)
        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$runId}/run")->assertOk();
        // Re-processing a processed run ends processed again, not stuck in "processing".
        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$runId}/run")->assertOk();
        $this->assertSame('processed', PayrollRun::find($runId)->status);

        // Not visible to the employee until finalized.
        $slip = Payslip::where('payroll_run_id', $runId)->where('employee_id', $emp->id)->firstOrFail();
        $this->assertEquals(1, (float) $slip->lop_days);
        $this->actingAs($staff, 'sanctum')->getJson('/api/payslips')->assertJsonPath('meta.total', 0);
        $this->actingAs($staff, 'sanctum')->getJson("/api/payslips/{$slip->id}")->assertNotFound();

        // HR prepares; only a checker with payroll.finalize publishes.
        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$runId}/finalize")->assertForbidden();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$runId}/finalize")->assertOk();

        $this->actingAs($staff, 'sanctum')->getJson('/api/payslips')->assertJsonPath('meta.total', 1);
        $pdf = $this->actingAs($staff, 'sanctum')->get("/api/payslips/{$slip->id}/pdf");
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        // The month's attendance is now locked against reprocessing.
        $this->assertNotNull(Attendance::where('employee_id', $emp->id)->whereDate('date', '2026-06-05')->value('locked_at'));
        $stats = app(AttendanceProcessor::class)->processEmployee($emp->fresh(), '2026-06-05', '2026-06-05');
        $this->assertSame(1, $stats['skipped']);

        // A finalized run can't be re-run or deleted, only reopened (then paid runs are closed for good).
        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$runId}/run")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$runId}/mark-paid", ['payment_reference' => 'NEFT-0626'])->assertOk();
        $this->assertSame('paid', PayrollRun::find($runId)->status);
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$runId}/reopen")->assertStatus(422);

        $this->branch->update(['salary_debit_account' => '68560500000008']);
        $emp->update(['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        $this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$runId}/bank-export")->assertOk();
    }

    public function test_reopening_unpublishes_payslips_and_unlocks_attendance(): void
    {
        ['user' => $admin] = $this->makeUser('branch_admin', $this->branch, false);
        $emp = $this->employeeWithSalary(['basic' => 20000]);
        Attendance::create(['employee_id' => $emp->id, 'date' => '2026-06-05', 'status' => 'absent', 'source' => 'system']);
        $run = $this->makeRun();

        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/reopen")->assertOk();

        $this->assertSame('processed', $run->fresh()->status);
        $this->assertNull(Payslip::where('payroll_run_id', $run->id)->value('published_at'));
        $this->assertNull(Attendance::where('employee_id', $emp->id)->value('locked_at'));
    }
}
