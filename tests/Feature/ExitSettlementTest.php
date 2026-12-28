<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeExit;
use App\Models\EmployeeLoan;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\LoanRecovery;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\StatutoryRule;
use App\Models\User;
use App\Services\Payroll\LoanService;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Exit & full-and-final settlement, managed from the employee screen and paid through payroll. */
class ExitSettlementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $hr;

    private User $branchAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $this->branch = $this->makeBranch($this->makeCompany('Legacy Motors'));
        $this->branch->update(['payroll_days_in_month' => 30, 'state' => 'Kerala']);
        $this->branch->update(['attendance_settings' => array_merge($this->branch->attendance_settings ?? [], ['missing_day_policy' => 'paid'])]);
        $this->owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        $this->hr = $this->makeUser('hr', $this->branch)['user'];
        $this->branchAdmin = $this->makeUser('branch_admin', $this->branch)['user'];
    }

    /** Basic 12,000 + HRA 6,000 = gross 18,000; joined 2020-01-01. */
    private function staff(string $joined = '2020-01-01', float $basic = 12000, float $hra = 6000): array
    {
        $c = fn (array $a) => SalaryComponent::firstOrCreate(['branch_id' => $this->branch->id, 'code' => $a['code']], $a);
        $basicC = $c(['name' => 'Basic Salary', 'code' => 'BASIC', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true, 'pf_applicable' => true, 'esi_applicable' => true]);
        $hraC = $c(['name' => 'HRA', 'code' => 'HRA', 'type' => 'earning', 'calculation_type' => 'fixed', 'esi_applicable' => true]);
        $made = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => $joined, 'notice_period_days' => 30]);
        SalaryStructure::create(['employee_id' => $made['employee']->id, 'component_id' => $basicC->id, 'amount' => $basic, 'effective_from' => $joined]);
        SalaryStructure::create(['employee_id' => $made['employee']->id, 'component_id' => $hraC->id, 'amount' => $hra, 'effective_from' => $joined]);

        return $made;
    }

    private function initiate(Employee $employee, array $overrides = [], ?User $as = null): EmployeeExit
    {
        $id = $this->actingAs($as ?? $this->hr, 'sanctum')->postJson("/api/employees/{$employee->id}/exit", array_merge([
            'type' => 'resignation', 'resignation_date' => '2026-10-01', 'last_working_day' => '2026-10-31',
            'notice_period_days' => 30, 'notice_action' => 'waive',
        ], $overrides))->assertCreated()->json('data.id');

        return EmployeeExit::findOrFail($id);
    }

    private function approve(EmployeeExit $exit): EmployeeExit
    {
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/exits/{$exit->id}/submit")->assertOk();
        $this->actingAs($this->branchAdmin, 'sanctum')->postJson("/api/exits/{$exit->id}/approve")->assertOk();

        return $exit->fresh();
    }

    private function process(int $month): PayrollRun
    {
        $run = PayrollRun::where('branch_id', $this->branch->id)->where('year', 2026)->where('month', $month)->first()
            ?? PayrollRun::create(['branch_id' => $this->branch->id, 'month' => $month, 'year' => 2026]);

        return app(PayrollRunService::class)->process($run, $this->owner);
    }

    private function line(EmployeeExit $exit, string $key): ?array
    {
        return collect($exit->settlement['lines'])->firstWhere('key', $key);
    }

    public function test_new_exit_reasons_are_accepted_and_labelled(): void
    {
        foreach (['contract_ended' => 'Contract ended', 'absconding' => 'Stopped coming', 'other' => 'Other'] as $type => $label) {
            $exit = $this->initiate($this->staff()['employee'], ['type' => $type]);
            $this->assertSame($type, $exit->type);
            $this->assertSame($label, EmployeeExit::typeLabel($exit->type));
        }
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/employees/{$this->staff()['employee']->id}/exit", [
            'type' => 'fired', 'resignation_date' => '2026-10-01', 'last_working_day' => '2026-10-31',
        ])->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_login_stays_active_until_the_day_after_the_last_working_day(): void
    {
        ['employee' => $emp, 'user' => $login] = $this->staff();
        $exit = $this->initiate($emp);

        $this->assertSame('initiated', $exit->status);
        $this->assertSame('2026-10-31', $emp->fresh()->date_of_leaving->toDateString()); // drives leaver proration
        $this->assertSame('active', $emp->fresh()->status);

        $this->artisan('exits:disable-logins')->assertSuccessful();
        $this->assertTrue($login->fresh()->is_active);

        $this->travelTo(now()->setDate(2026, 10, 31)->setTime(18, 0));
        $this->artisan('exits:disable-logins')->assertSuccessful();
        $this->assertTrue($login->fresh()->is_active); // still the last working day

        $this->travelTo(now()->setDate(2026, 11, 1)->setTime(9, 0));
        $this->artisan('exits:disable-logins')->assertSuccessful();
        $this->assertFalse($login->fresh()->is_active);
        $this->assertNotNull($exit->fresh()->login_disabled_at);
    }

    public function test_notice_shortfall_is_recovered_at_gross_per_day(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->initiate($emp, ['resignation_date' => '2026-10-16', 'notice_action' => 'recover']);

        $line = $this->line($exit, 'notice_recovery');
        $this->assertSame('deduction', $line['side']);
        $this->assertEquals(8709.68, $line['amount']); // 18,000 ÷ 31 × 15 days short
        $this->assertSame(15, $exit->settlement['notice']['shortfall']);

        // Waived: no line at all.
        $this->actingAs($this->hr, 'sanctum')->putJson("/api/exits/{$exit->id}", ['notice_action' => 'waive'])->assertOk();
        $this->assertNull($this->line($exit->fresh(), 'notice_recovery'));
    }

    public function test_leave_encashment_is_balance_times_basic_over_divisor(): void
    {
        ['employee' => $emp] = $this->staff('2020-01-01', 26000, 0);
        $el = LeaveType::create(['branch_id' => $this->branch->id, 'name' => 'Earned Leave', 'code' => 'EL', 'days_per_year' => 12, 'paid' => true, 'encashable' => true]);
        $cl = LeaveType::create(['branch_id' => $this->branch->id, 'name' => 'Casual Leave', 'code' => 'CL', 'days_per_year' => 12, 'paid' => true, 'encashable' => false]);
        LeaveBalance::create(['employee_id' => $emp->id, 'leave_type_id' => $el->id, 'year' => 2026, 'allocated' => 12, 'balance' => 12]);
        LeaveBalance::create(['employee_id' => $emp->id, 'leave_type_id' => $cl->id, 'year' => 2026, 'allocated' => 5, 'balance' => 5]);

        $exit = $this->initiate($emp);
        $this->assertEquals(12000, $this->line($exit, "encash:{$el->id}")['amount']); // 12 × 26,000 ÷ 26
        $this->assertNull($this->line($exit, "encash:{$cl->id}")); // not encashable

        $this->actingAs($this->hr, 'sanctum')->putJson("/api/exits/{$exit->id}", ['encashment_divisor' => 30])->assertOk();
        $this->assertEquals(10400, $this->line($exit->fresh(), "encash:{$el->id}")['amount']);
    }

    public function test_line_edits_need_a_reason_and_are_audited(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->initiate($emp);
        $lines = fn (?string $reason) => ['lines' => [
            ['key' => 'gratuity', 'amount' => 1000, 'reason' => $reason],
            ['label' => 'Uniform not returned', 'side' => 'deduction', 'amount' => 750],
        ]];

        $this->actingAs($this->hr, 'sanctum')->putJson("/api/exits/{$exit->id}", $lines(null))->assertStatus(422);
        $this->actingAs($this->hr, 'sanctum')->putJson("/api/exits/{$exit->id}", $lines('Agreed with employee'))->assertOk();

        $exit->refresh();
        $this->assertSame('draft', $exit->status);
        $this->assertEquals(1000, $this->line($exit, 'gratuity')['amount']);
        $this->assertTrue($this->line($exit, 'gratuity')['edited']);
        $manual = collect($exit->settlement['lines'])->firstWhere('label', 'Uniform not returned');
        $this->assertEquals(750, $manual['amount']);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $exit->id, 'event' => 'line_changed']);
    }

    public function test_preparer_cannot_approve_and_hr_cannot_approve_at_all(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->initiate($emp, [], $this->branchAdmin);
        $this->actingAs($this->branchAdmin, 'sanctum')->postJson("/api/exits/{$exit->id}/submit")->assertOk();
        $this->assertSame('pending', $exit->fresh()->status);

        $this->actingAs($this->branchAdmin, 'sanctum')->postJson("/api/exits/{$exit->id}/approve")->assertForbidden(); // maker
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/exits/{$exit->id}/approve")->assertForbidden(); // no exits.approve
        $this->assertSame('pending', $exit->fresh()->status);

        $this->actingAs($this->owner, 'sanctum')->postJson("/api/exits/{$exit->id}/approve")->assertOk();
        $this->assertSame('approved', $exit->fresh()->status);
        $this->assertSame($this->owner->id, $exit->fresh()->approved_by);
    }

    public function test_decision_goes_to_the_employee_when_the_preparer_has_left(): void
    {
        ['employee' => $emp, 'user' => $login] = $this->staff();
        $exit = $this->initiate($emp);
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/exits/{$exit->id}/submit")->assertOk();
        $this->hr->update(['is_active' => false]);

        $this->actingAs($this->branchAdmin, 'sanctum')->postJson("/api/exits/{$exit->id}/approve")->assertOk();
        $this->assertContains('exit.decided', $login->fresh()->notifications()->get()->pluck('data.event')->all());
    }

    public function test_approval_adds_labelled_adjustments_to_the_final_month(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->approve($this->initiate($emp, ['resignation_date' => '2026-10-16', 'notice_action' => 'recover']));

        $this->assertSame('approved', $exit->status);
        $run = $exit->payrollRun;
        $this->assertSame([2026, 10], [$run->year, $run->month]);
        $adjustments = PayrollRunAdjustment::with('component')->where('payroll_run_id', $run->id)->where('employee_id', $emp->id)->get();
        $this->assertSame(['FNF_GRAT', 'FNF_NOTICE_REC'], $adjustments->pluck('component.code')->sort()->values()->all());
        $gratuity = $adjustments->firstWhere('component.code', 'FNF_GRAT');
        $this->assertEquals(48461.54, $gratuity->amount); // 15/26 × 12,000 × 7 (6y 10m rounds up)
        $this->assertSame('Gratuity', $gratuity->note);
        $this->assertTrue($gratuity->meta['pt_exempt']);
        $this->assertFalse($gratuity->component->pf_applicable);
        $this->assertFalse($gratuity->component->esi_applicable);
    }

    public function test_a_processed_final_run_goes_back_to_draft_on_approval(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->initiate($emp);
        $run = $this->process(10);
        $this->assertSame('processed', $run->fresh()->status);

        $this->approve($exit);

        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_a_finalized_final_month_moves_the_settlement_to_the_next_open_month(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 5));
        ['employee' => $emp] = $this->staff();
        $september = $this->process(9);
        app(PayrollRunService::class)->finalize($september->fresh(), $this->owner);

        $exit = $this->initiate($emp, ['resignation_date' => '2026-09-01', 'last_working_day' => '2026-09-30']);
        $this->assertTrue($exit->settlement['shifted']);
        $this->assertSame('2026-10', $exit->settlement['pay_month']);

        $exit = $this->approve($exit);
        $this->assertSame(10, $exit->payrollRun->month);
        $this->assertTrue($exit->settlement['posted']['shifted']);

        // October's run includes the leaver just for the settlement.
        $october = $this->process(10);
        $slip = Payslip::where('payroll_run_id', $october->id)->where('employee_id', $emp->id)->firstOrFail();
        $this->assertNotNull(collect($slip->breakdown_json['earnings'])->firstWhere('code', 'FNF_GRAT'));
    }

    public function test_outstanding_loan_is_recovered_in_full_by_the_final_payroll(): void
    {
        ['employee' => $emp] = $this->staff();
        $loan = app(LoanService::class)->create($emp, ['type' => 'loan', 'principal' => 30000, 'interest_rate' => 0,
            'tenure_months' => 6, 'start_month' => 8, 'start_year' => 2026], $this->owner);
        $this->process(8);
        $this->process(9); // 2 × 5,000 recovered

        $exit = $this->initiate($emp);
        $this->assertEquals(20000, $this->line($exit, "loan:{$loan->id}")['amount']);

        $this->approve($exit);
        $october = $this->process(10);
        $deductions = collect(Payslip::where('payroll_run_id', $october->id)->where('employee_id', $emp->id)->firstOrFail()->breakdown_json['deductions']);

        $this->assertEquals(20000, $deductions->firstWhere('code', 'FNF_LOAN')['amount']);
        $this->assertNull($deductions->firstWhere('code', 'LOAN')); // no EMI on top
        $this->assertEquals(30000, LoanRecovery::where('employee_loan_id', $loan->id)->sum('amount'));
        $this->assertSame('settled', app(LoanService::class)->present(EmployeeLoan::find($loan->id))['state']);
    }

    public function test_gratuity_is_kept_out_of_pf_esi_and_pt_wages(): void
    {
        StatutoryRule::create(['branch_id' => $this->branch->id, 'rule_type' => 'PF', 'config_json' => config('statutory.pf'), 'is_active' => true, 'country' => 'IN']);
        StatutoryRule::create(['branch_id' => $this->branch->id, 'rule_type' => 'ESI', 'config_json' => config('statutory.esi'), 'is_active' => true, 'country' => 'IN']);
        StatutoryRule::create(['branch_id' => $this->branch->id, 'rule_type' => 'PT', 'config_json' => ['state' => 'Karnataka'] + config('statutory.pt.Karnataka'), 'is_active' => true, 'country' => 'IN']);
        ['employee' => $emp] = $this->staff();

        $this->approve($this->initiate($emp));
        $slip = Payslip::where('payroll_run_id', $this->process(10)->id)->where('employee_id', $emp->id)->firstOrFail();

        $this->assertEqualsWithDelta(18000 + 48461.54, (float) $slip->gross_pay, 0.001);
        $this->assertEquals(12000, $slip->pf_wage);   // basic only
        $this->assertEquals(18000, $slip->esi_wage);  // salary only
        $this->assertEquals(0, $slip->professional_tax); // ₹18,000 is under Karnataka's ₹25,000 slab; gratuity doesn't count
    }

    public function test_exit_closes_when_the_paying_run_is_finalized(): void
    {
        ['employee' => $emp, 'user' => $login] = $this->staff();
        $exit = $this->approve($this->initiate($emp));

        $run = $this->process(10);
        app(PayrollRunService::class)->finalize($run->fresh(), $this->owner);

        $exit->refresh();
        $this->assertSame('closed', $exit->status);
        $this->assertSame('payroll', $exit->closed_via);
        $this->assertSame('terminated', $emp->fresh()->status);
        $this->assertSame('2026-10-31', $emp->fresh()->date_of_leaving->toDateString());
        $this->assertFalse($login->fresh()->is_active);
    }

    public function test_cancelling_restores_the_leaving_date(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->initiate($emp);

        $this->actingAs($this->hr, 'sanctum')->postJson("/api/exits/{$exit->id}/cancel")->assertOk();

        $this->assertSame('cancelled', $exit->fresh()->status);
        $this->assertNull($emp->fresh()->date_of_leaving);
        $this->initiate($emp); // a new exit can be started
    }

    public function test_statement_and_letters_download(): void
    {
        ['employee' => $emp] = $this->staff();
        $exit = $this->initiate($emp);

        $this->actingAs($this->hr, 'sanctum')->get("/api/exits/{$exit->id}/statement")->assertOk()->assertHeader('content-type', 'application/pdf');
        foreach (['relieving', 'experience'] as $type) {
            $pdf = $this->actingAs($this->hr, 'sanctum')->get("/api/exits/{$exit->id}/letter?type={$type}")->assertOk()->getContent();
            $this->assertSame(1, preg_match_all('#/Type\s*/Page\b#', $pdf), "{$type} letter must fit one A4 page");
        }
        $this->assertDatabaseHas('certificate_templates', ['branch_id' => $this->branch->id, 'type' => 'relieving', 'status' => 'published']);
    }
}
