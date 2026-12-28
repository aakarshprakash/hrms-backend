<?php

namespace Tests\Feature\Golden;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeExit;
use App\Models\EmployeeLoan;
use App\Models\Leave;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdvanceRequest;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Services\Payroll\LoanService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\PayslipPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The golden scenario: every expected figure is the hand calculation in
 * docs/qa/PAYROLL-GOLDEN-SCENARIO.md (sections 3-5), asserted to the paisa.
 */
class GoldenScenarioTest extends TestCase
{
    use GoldenSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGoldenCompany();
    }

    private function payslip(PayrollRun $run, Employee $employee): Payslip
    {
        return Payslip::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->firstOrFail();
    }

    private function inbox($user, string $module): int
    {
        return count($this->actingAs($user, 'sanctum')->getJson('/api/approvals')->assertOk()->json("data.{$module}"));
    }

    private function leaveType(string $code): int
    {
        return LeaveType::withoutGlobalScopes()->where('branch_id', $this->x->id)->where('code', $code)->value('id');
    }

    private function applyLeave($user, string $code, string $date): int
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/leaves', ['leave_type_id' => $this->leaveType($code), 'start_date' => $date, 'end_date' => $date])
            ->assertCreated()->json('data.id');
    }

    private function assertMoney(float $expected, $actual, string $what): void
    {
        $this->assertSame(number_format($expected, 2, '.', ''), number_format((float) $actual, 2, '.', ''), $what);
    }

    public function test_branch_x_october_joiner_and_full_month_with_leave_regularization_and_approvals(): void
    {
        // HR switches this branch's HRA to a fixed amount (as at Legacy TVS).
        $hraX = SalaryComponent::withoutGlobalScopes()->where('branch_id', $this->x->id)->where('code', 'HRA')->firstOrFail();
        $this->actingAs($this->hr, 'sanctum')->putJson("/api/salary-components/{$hraX->id}", ['calculation_type' => 'fixed'])->assertOk();

        [$b, $bUser] = $this->hire($this->x, 'Bindu', '2025-04-01', ['reporting_manager_id' => $this->m->employee_id]);
        $this->setGross($b, 18000, '2025-04-01');
        $lines = SalaryStructure::with('component')->where('employee_id', $b->id)->get()->mapWithKeys(fn ($s) => [$s->component->code => (float) $s->amount]);
        $this->assertEquals(['BASIC' => 9000.0, 'HRA' => 3600.0, 'CONV' => 1600.0, 'SPL' => 3800.0], $lines->sortKeys()->all() + [], 'fixed HRA stored in rupees');

        // 6 Oct late; B asks to change the in-time to 09:30; the manager rejects it.
        $this->at('2026-10-07 12:00');
        $rejectReg = $this->actingAs($bUser, 'sanctum')->postJson('/api/attendance/regularizations', [
            'date' => '2026-10-06', 'reason' => 'Traffic', 'requested_check_in' => '09:30'])->assertCreated()->json('data.id');
        $this->at('2026-10-08 10:00');
        $this->actingAs($this->m, 'sanctum')->postJson("/api/attendance/regularizations/{$rejectReg}/reject")->assertOk();

        // 9 Oct: the device was down; B regularizes the whole day; the manager approves.
        $this->at('2026-10-10 11:00');
        $okReg = $this->actingAs($bUser, 'sanctum')->postJson('/api/attendance/regularizations', [
            'date' => '2026-10-09', 'reason' => 'Device down', 'requested_check_in' => '09:30', 'requested_check_out' => '19:00'])->assertCreated()->json('data.id');
        $this->assertSame(1, $this->inbox($this->m, 'regularization'));
        $this->actingAs($this->m, 'sanctum')->postJson("/api/attendance/regularizations/{$okReg}/approve")->assertOk();

        // Casual leave on 13 Oct: who sees it, who may decide it.
        $cl13 = $this->applyLeave($bUser, 'CL', '2026-10-13');
        $this->assertSame(1, $this->inbox($this->m, 'leave'), 'reporting manager');
        $this->assertSame(1, $this->inbox($this->hr, 'leave'), 'HR may step in');
        $this->assertSame(1, $this->inbox($this->owner, 'leave'), 'owner may step in');
        $this->assertSame(0, $this->inbox($this->m2, 'leave'), 'another manager sees nothing');
        $this->actingAs($bUser, 'sanctum')->getJson('/api/approvals')->assertForbidden();
        $this->assertContains($this->actingAs($this->m2, 'sanctum')->postJson("/api/leaves/{$cl13}/approve")->status(), [403, 404]);
        $this->actingAs($this->m, 'sanctum')->postJson("/api/leaves/{$cl13}/approve")->assertOk();

        // A joins on 12 Oct (Add-employee API); unpaid leave, a rejected and an approved-then-cancelled request for B.
        $this->at('2026-10-12 10:00');
        [$a] = $this->hire($this->x, 'Arun', '2026-10-12');
        $lop14 = $this->applyLeave($bUser, 'LOP', '2026-10-14');
        $cl15 = $this->applyLeave($bUser, 'CL', '2026-10-15');
        $cl16 = $this->applyLeave($bUser, 'CL', '2026-10-16');
        $this->assertSame(3, $this->inbox($this->m, 'leave'));
        $this->at('2026-10-13 10:00');
        $this->actingAs($this->m, 'sanctum')->postJson("/api/leaves/{$lop14}/approve")->assertOk();
        $this->actingAs($this->m, 'sanctum')->postJson("/api/leaves/{$cl15}/reject")->assertOk();
        $this->actingAs($this->m, 'sanctum')->postJson("/api/leaves/{$cl16}/approve")->assertOk();
        $this->assertSame(0, $this->inbox($this->m, 'leave'));
        $balance = fn () => (float) LeaveBalance::withoutGlobalScopes()->where('employee_id', $b->id)->where('leave_type_id', $this->leaveType('CL'))->where('year', 2026)->value('balance');
        $this->assertEquals(10.0, $balance(), '12 - 13 Oct - 16 Oct');

        // A's salary is entered two days after joining (the screen defaults to today), B cancels 16 Oct.
        $this->at('2026-10-14 10:00');
        $this->setGross($a, 25000, '2026-10-14');
        $this->actingAs($bUser, 'sanctum')->postJson("/api/leaves/{$cl16}/cancel")->assertOk();
        $this->assertEquals(11.0, $balance(), 'cancelled leave restored');
        $this->assertSame('rejected', Leave::withoutGlobalScopes()->find($cl15)->status);

        $this->at('2026-10-22 10:00');
        $this->setGross($a, 29500, '2026-10-22');

        // The month's device punches.
        $this->punches($this->x, $b, '2026-10-01', '2026-10-31', ['2026-10-08', '2026-10-09', '2026-10-13', '2026-10-14'],
            ['2026-10-06' => ['09:52', '19:05'], '2026-10-07' => ['09:28', '13:00']]);
        $this->punches($this->x, $a, '2026-10-12', '2026-10-31');

        // ── Payroll: HR processes, processes again, the owner finalizes ──
        $this->at('2026-11-02 10:00');
        $run = $this->processRun($this->x, 10);
        $this->assertSame('processed', $run->status);
        $run = $this->processRun($this->x, 10); // re-processing a processed run
        $this->assertSame('processed', $run->status);
        $this->assertEqualsCanonicalizing(['PF', 'ESI', 'PT', 'TAX'],
            $this->actingAs($this->hr, 'sanctum')->getJson("/api/payroll-runs/{$run->id}")->json('data.statutory_rules'));

        // B's attendance, day by day.
        $status = Attendance::withoutGlobalScopes()->where('employee_id', $b->id)->whereBetween('date', ['2026-10-01', '2026-10-31'])
            ->get()->mapWithKeys(fn ($r) => [$r->date->toDateString() => $r->status]);
        $this->assertSame(31, $status->count());
        foreach (['2026-10-02' => 'holiday', '2026-10-04' => 'weekly_off', '2026-10-06' => 'late', '2026-10-07' => 'half_day', '2026-10-08' => 'absent',
            '2026-10-09' => 'present', '2026-10-13' => 'on_leave', '2026-10-14' => 'on_leave', '2026-10-15' => 'present', '2026-10-16' => 'present'] as $date => $expected) {
            $this->assertSame($expected, $status[$date], $date);
        }
        $this->assertSame(['absent' => 1, 'half_day' => 1, 'holiday' => 1, 'late' => 1, 'on_leave' => 2, 'present' => 21, 'weekly_off' => 4],
            $status->countBy()->sortKeys()->all());

        // B: LOP 2.5, payable 27.5 (doc section 4).
        $pb = $this->payslip($run, $b);
        $att = $pb->breakdown_json['attendance'];
        $this->assertEquals([2.5, 27.5, 22, 1, 1.0, 1.0, 0], [$att['lop_days'], $att['payable_days'], $att['present_days'], $att['paid_leave_days'],
            $att['unpaid_leave_days'], $att['half_days'], $att['missing_days']]);
        $earned = collect($pb->breakdown_json['earnings'])->mapWithKeys(fn ($e) => [$e['code'] => $e['earned']]);
        $this->assertEquals(['BASIC' => 8250.0, 'HRA' => 3300.0, 'CONV' => 1466.67, 'SPL' => 3483.33], $earned->all());
        $this->assertMoney(16500.00, $pb->gross_pay, 'B gross');
        $this->assertMoney(990, $pb->pf_employee, 'B PF');
        $this->assertMoney(124, $pb->esi_employee, 'B ESI');
        $this->assertMoney(537, $pb->esi_employer, 'B ESI employer');
        $this->assertMoney(0, $pb->professional_tax, 'B PT');
        $this->assertMoney(0, $pb->tds, 'B TDS');
        $this->assertMoney(1114.00, $pb->total_deductions, 'B deductions');
        $this->assertMoney(15386.00, $pb->net_pay, 'B net');
        $this->assertMoney(18109.00, $pb->employer_cost, 'B employer cost');
        $this->assertEquals([303, 687, 41, 41], array_map(fn ($k) => $pb->breakdown_json['statutory']['pf'][$k], ['employer_epf', 'employer_eps', 'edli', 'admin']));

        // B's payslip as shown (screen / PDF / mobile).
        $shown = app(PayslipPresenter::class)->present($pb);
        $this->assertEquals([9000.0, 3600.0, 1600.0, 3800.0], array_column($shown['earnings'], 'amount'));
        $this->assertSame(['Loss of pay (2.5 days)', 1500.0], [$shown['deductions'][0]['name'], $shown['deductions'][0]['amount']]);
        $this->assertEquals([18000.0, 2614.0, 15386.0], [$shown['gross'], $shown['total_deductions'], $shown['net']]);
        $this->assertMoney(1500.00, $pb->breakdown_json['totals']['lop'], 'LOP the web and mobile apps show');

        // A: joiner (20 calendar days) with a revision paid by effective date.
        $pa = $this->payslip($run, $a);
        $this->assertEquals([20.0, 0.0, 20.0], [$pa->breakdown_json['attendance']['employed_basis_days'], (float) $pa->lop_days, (float) $pa->payable_days]);
        $monthly = collect($pa->breakdown_json['earnings'])->mapWithKeys(fn ($e) => [$e['code'] => $e['monthly']]);
        $this->assertEquals(['BASIC' => 13650.0, 'HRA' => 5460.0, 'CONV' => 1600.0, 'SPL' => 6540.0], $monthly->all(), 'monthly by effective date');
        $earned = collect($pa->breakdown_json['earnings'])->mapWithKeys(fn ($e) => [$e['code'] => $e['earned']]);
        $this->assertEquals(['BASIC' => 9100.0, 'HRA' => 3640.0, 'CONV' => 1066.67, 'SPL' => 4360.0], $earned->all());
        $this->assertMoney(18166.67, $pa->gross_pay, 'A gross');
        $this->assertMoney(1092, $pa->pf_employee, 'A PF');
        $this->assertMoney(0, $pa->esi_employee, 'A ESI (over the ceiling)');
        $this->assertMoney(17074.67, $pa->net_pay, 'A net');
        $this->assertMoney(19350.67, $pa->employer_cost, 'A employer cost');
        $shownA = app(PayslipPresenter::class)->present($pa);
        $this->assertEquals([18166.67, 1092.0, 17074.67], [$shownA['gross'], $shownA['total_deductions'], $shownA['net']]);
        $this->assertNotContains('Loss of pay', array_map(fn ($d) => substr($d['name'], 0, 11), $shownA['deductions']), 'days before joining are not LOP');

        // Run totals = sum of payslips (doc section 4 table).
        $t = $run->totals;
        $this->assertSame(2, $t['employees']);
        foreach (['gross' => 34666.67, 'deductions' => 2206.00, 'net' => 32460.67, 'employer_cost' => 37459.67, 'pf_employee' => 2082, 'pf_employer' => 2082,
            'esi_employee' => 124, 'esi_employer' => 537, 'professional_tax' => 0, 'tds' => 0, 'lop_days' => 2.5, 'lop_amount' => 1500.00] as $key => $expected) {
            $this->assertMoney($expected, $t[$key], "run total {$key}");
        }
        $sum = Payslip::withoutGlobalScopes()->where('payroll_run_id', $run->id);
        $this->assertMoney(32460.67, (clone $sum)->sum('net_pay'), 'sum of payslips');

        // The employee can't see an unpublished payslip; the owner (not the processor) finalizes.
        $this->assertCount(0, $this->actingAs($bUser, 'sanctum')->getJson('/api/payslips?mine=1')->json('data'));
        $run = $this->finalizeRun($run);
        $this->assertSame('finalized', $run->status);
        $mine = $this->actingAs($bUser, 'sanctum')->getJson('/api/payslips?mine=1')->assertOk()->json('data');
        $this->assertCount(1, $mine);
        $this->assertMoney(15386.00, $mine[0]['net_pay'], 'B sees her net');

        // Salary register (CSV) and bank file carry the same totals.
        $csv = array_map('str_getcsv', array_filter(explode("\n", $this->actingAs($this->hr, 'sanctum')->get("/api/payroll-runs/{$run->id}/register")->assertOk()->streamedContent())));
        $head = array_map(fn ($h) => preg_replace('/^\xEF\xBB\xBF/', '', $h), array_shift($csv));
        $col = fn (string $name) => round(array_sum(array_map(fn ($r) => (float) $r[array_search($name, $head, true)], $csv)), 2);
        $this->assertCount(2, $csv);
        $this->assertMoney(36166.67, $col('Gross'), 'register gross (at rate) = 18,166.67 + 18,000');
        $this->assertMoney(1500.00, $col('Loss of pay'), 'register LOP');
        $this->assertMoney(3706.00, $col('Total deductions'), 'register deductions = 1,092 + 2,614');
        $this->assertMoney(32460.67, $col('Net pay'), 'register net');

        $this->actingAs($this->hr, 'sanctum')->get("/api/payroll-runs/{$run->id}/bank-export")->assertOk();
        $export = Activity::where('event', 'bank_export')->where('subject_id', $run->id)->latest('id')->firstOrFail();
        $this->assertMoney(32460.67, $export->properties['total'], 'bank file total');
        $this->assertSame(2, $export->properties['employees']);
    }

    public function test_branch_y_advance_then_exit_with_full_and_final_and_no_pay_after(): void
    {
        [$c, $cUser] = $this->hire($this->y, 'Chitra', '2023-06-01', ['notice_period_days' => 30]);
        $this->setGross($c, 30000, '2023-06-01');
        $hraLine = SalaryStructure::with('component')->where('employee_id', $c->id)->get()->first(fn ($s) => $s->component->code === 'HRA');
        $this->assertEquals(40.0, (float) $hraLine->amount, '% of basic HRA stored as the percentage');

        // Salary advance: HR approves step 1 choosing October as the first deduction; the owner gives final approval.
        $this->at('2026-09-25 11:00');
        $adv = $this->actingAs($cUser, 'sanctum')->postJson('/api/salary-advances', ['amount' => 10000, 'recover_months' => 3, 'reason' => 'Family function'])
            ->assertCreated()->json('data.id');
        $this->assertSame([1, 1, 0], [$this->inbox($this->hr, 'salary_advance'), $this->inbox($this->owner, 'salary_advance'), $this->inbox($this->m, 'salary_advance')]);
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/salary-advances/{$adv}/approve", ['start_month' => 10, 'start_year' => 2026])->assertOk();
        $this->assertSame([0, 1], [$this->inbox($this->hr, 'salary_advance'), $this->inbox($this->owner, 'salary_advance')]);
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/salary-advances/{$adv}/approve")->assertOk();
        $loan = EmployeeLoan::withoutGlobalScopes()->findOrFail(SalaryAdvanceRequest::withoutGlobalScopes()->find($adv)->employee_loan_id);
        $this->assertEquals([10, 2026, 3333.33, 10000.0, 3], [$loan->start_month, $loan->start_year, (float) $loan->emi, (float) $loan->total_payable, $loan->tenure_months]);

        // Nobody approves their own request: HR's own advance.
        $own = $this->actingAs($this->hr, 'sanctum')->postJson('/api/salary-advances', ['amount' => 2000, 'recover_months' => 1])->assertCreated()->json('data.id');
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/salary-advances/{$own}/approve")->assertForbidden();

        $this->punches($this->y, $c, '2026-10-01', '2026-11-14');

        // Resignation on 20 Oct, last day 14 Nov; notice shortfall recovered.
        $this->at('2026-10-20 11:00');
        $exitId = $this->actingAs($this->hr, 'sanctum')->postJson("/api/employees/{$c->id}/exit", [
            'type' => 'resignation', 'resignation_date' => '2026-10-20', 'last_working_day' => '2026-11-14',
            'notice_period_days' => 30, 'notice_action' => 'recover'])->assertCreated()->json('data.id');

        // The daily leave-accrual job (00:30 UTC) on 2 Nov, then October payroll.
        $this->at('2026-11-02 06:00');
        $this->artisan('hrms:accrue-leave-balances')->assertSuccessful();
        $this->at('2026-11-02 10:00');
        $oct = $this->processRun($this->y, 10);
        $p = $this->payslip($oct, $c);
        $this->assertMoney(30000.00, $p->gross_pay, 'C October gross');
        $this->assertSame([['Salary advance recovery', 3333.33], ['Provident Fund', 1800.0]],
            array_map(fn ($d) => [$d['name'], (float) $d['amount']], $p->breakdown_json['deductions']));
        $this->assertMoney(24866.67, $p->net_pay, 'C October net');
        $this->assertMoney(31950.00, $p->employer_cost, 'C October employer cost');
        $this->assertMoney(24866.67, $oct->totals['net'], 'Y October run net');
        $this->finalizeRun($oct);
        $this->assertMoney(6666.67, app(LoanService::class)->present($loan->fresh())['outstanding'], 'owed after EMI 1');
        $this->assertSame([['2026-11', 3333.33], ['2026-12', 3333.34]],
            array_map(fn ($s) => [$s['month'], $s['amount']], app(LoanService::class)->present($loan->fresh())['schedule']), 'last instalment takes the remainder');

        // Login: active through the last working day, off from the next (company time).
        $this->at('2026-11-14 23:30');
        $this->artisan('exits:disable-logins')->assertSuccessful();
        $this->assertTrue($cUser->fresh()->is_active);
        $this->at('2026-11-15 01:30');
        $this->artisan('exits:disable-logins')->assertSuccessful();
        $this->assertFalse($cUser->fresh()->is_active);

        // F&F: HR submits, the owner (no Branch Admin here) approves; it goes to November payroll.
        $this->at('2026-11-16 11:00');
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/exits/{$exitId}/submit")->assertOk();
        $this->assertSame(1, $this->inbox($this->owner, 'exit'));
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/exits/{$exitId}/approve")->assertOk();
        $exit = EmployeeExit::withoutGlobalScopes()->findOrFail($exitId);
        $s = $exit->settlement;
        $line = fn (string $key) => (float) collect($s['lines'])->firstWhere('key', $key)['amount'];
        $this->assertMoney(7932.69, collect($s['lines'])->first(fn ($l) => str_starts_with($l['key'], 'encash:'))['amount'], 'encashment 13.75 x 15,000 / 26');
        $this->assertMoney(0, $line('gratuity'), 'gratuity (3 years)');
        $this->assertMoney(5000.00, $line('notice_recovery'), 'notice 5 days');
        $this->assertMoney(6666.67, $line("loan:{$loan->id}"), 'advance outstanding');
        $this->assertEquals([25, 5], [$s['notice']['served'], $s['notice']['shortfall']]);
        foreach (['earnings' => 7932.69, 'deductions' => 11666.67, 'net' => -3733.98, 'final_salary_net' => 12560.00, 'take_home' => 8826.02, 'recoverable' => 0] as $k => $v) {
            $this->assertMoney($v, $s['totals'][$k], "settlement {$k}");
        }
        $this->assertSame('2026-11', $s['pay_month']);

        // November payroll: final 14 days + F&F lines.
        $this->at('2026-12-01 10:00');
        $nov = $this->processRun($this->y, 11);
        $p = $this->payslip($nov, $c);
        $this->assertEquals([14.0, 14.0, 0.0], [$p->breakdown_json['attendance']['employed_basis_days'], (float) $p->payable_days, (float) $p->lop_days]);
        $this->assertEquals([['Basic', 7000.0], ['House Rent Allowance', 2800.0], ['Conveyance Allowance', 746.67], ['Special Allowance', 3453.33], ['Leave encashment', 7932.69]],
            array_map(fn ($e) => [$e['name'], (float) $e['earned']], $p->breakdown_json['earnings']));
        $this->assertEquals([['Notice pay recovery', 5000.0], ['Salary advance recovery (final)', 6666.67], ['Provident Fund', 840.0], ['Professional Tax', 750.0]],
            array_map(fn ($d) => [$d['name'], (float) $d['amount']], $p->breakdown_json['deductions']));
        $this->assertMoney(21932.69, $p->gross_pay, 'C November gross');
        $this->assertMoney(13256.67, $p->total_deductions, 'C November deductions');
        $this->assertMoney(8676.02, $p->net_pay, 'C November net');
        $this->assertMoney(22842.69, $p->employer_cost, 'C November employer cost');
        $this->assertMoney(0, $p->tds, 'C November TDS');
        $this->finalizeRun($nov);

        $exit->refresh();
        $this->assertSame('closed', $exit->status);
        $this->assertSame('terminated', $c->fresh()->status);
        $presented = app(LoanService::class)->present($loan->fresh());
        $this->assertEquals(['settled', 10000.0, 0.0], [$presented['state'], $presented['recovered'], $presented['outstanding']]);

        // December: C is not paid again.
        $this->at('2027-01-02 10:00');
        $dec = $this->processRun($this->y, 12);
        $this->assertFalse(app(PayrollRunService::class)->employeesFor($dec)->contains('id', $c->id));
        $this->assertSame(0, Payslip::withoutGlobalScopes()->where('payroll_run_id', $dec->id)->where('employee_id', $c->id)->count());
    }
}
