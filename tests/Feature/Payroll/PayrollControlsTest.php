<?php

namespace Tests\Feature\Payroll;

use App\Models\ApprovalFlow;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\LoanRecovery;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\StatutoryRule;
use App\Models\User;
use App\Services\ApprovalWorkflowService;
use App\Services\Payroll\LoanService;
use App\Services\Payroll\PayrollEngine;
use App\Services\Payroll\PayrollRunService;
use App\Services\Enquiries\EnquiryFile;
use App\Support\Xlsx;
use Illuminate\Http\UploadedFile;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Business-logic controls on payroll (BA review gaps 1-6, 10; security #12/#13).
 */
class PayrollControlsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private array $c = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->makeBranch($this->makeCompany('Grand Test Motors'));
        $this->branch->update(['payroll_days_in_month' => 30]);

        $make = fn (array $a) => SalaryComponent::create(['branch_id' => $this->branch->id] + $a);
        $this->c = [
            'basic' => $make(['name' => 'Basic', 'code' => 'BASIC', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true, 'pf_applicable' => true]),
            'canteen' => $make(['name' => 'Canteen', 'code' => 'CANT', 'type' => 'deduction', 'calculation_type' => 'fixed', 'prorate' => false]),
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** Unrecorded days are paid (old behaviour) -- isolates tests that aren't about attendance. */
    private function payMissingDays(): void
    {
        $this->branch->update(['attendance_settings' => ['missing_day_policy' => 'paid']]);
    }

    private function employee(float $basic, array $attrs = [], ?Branch $branch = null): Employee
    {
        $branch ??= $this->branch;
        $e = $this->makeUser('employee', $branch, true, array_merge(['date_of_joining' => '2025-01-01'], $attrs))['employee'];
        SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $this->c['basic']->id, 'amount' => $basic, 'effective_from' => '2025-01-01']);

        return $e->fresh('branch');
    }

    /** "present" rows on every weekday of the month from $from, except $skip. */
    private function presentOnWeekdays(Employee $e, int $year, int $month, array $skip = [], ?string $from = null): void
    {
        $start = CarbonImmutable::create($year, $month, 1);
        foreach (CarbonPeriod::create($from ?? $start->toDateString(), $start->endOfMonth()->toDateString()) as $d) {
            if (! $d->isWeekend() && ! in_array($d->toDateString(), $skip, true)) {
                Attendance::create(['employee_id' => $e->id, 'date' => $d->toDateString(), 'status' => 'present', 'source' => 'system']);
            }
        }
    }

    private function makeRun(int $month = 6, int $year = 2026, ?Branch $branch = null): PayrollRun
    {
        return PayrollRun::create(['branch_id' => ($branch ?? $this->branch)->id, 'month' => $month, 'year' => $year]);
    }

    private function admin(): User
    {
        return $this->makeUser('branch_admin', $this->branch, false)['user'];
    }

    /** Processed by one user, finalized by another. */
    private function finalizedRun(): PayrollRun
    {
        $run = $this->makeRun();
        app(PayrollRunService::class)->process($run, $this->makeUser('hr', $this->branch, false)['user']);
        app(PayrollRunService::class)->finalize($run->fresh(), $this->admin());

        return $run->fresh();
    }

    // ── 1. no attendance record = loss of pay ────────────────────────────

    public function test_working_days_with_no_attendance_record_are_loss_of_pay(): void
    {
        $e = $this->employee(30000);
        $this->presentOnWeekdays($e, 2026, 6, ['2026-06-10', '2026-06-11']);

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun());

        $this->assertEquals(2, $r['lop_days']);
        $this->assertEquals(28, $r['payable_days']);
        $this->assertEquals(2, $r['breakdown_json']['attendance']['missing_days']);
        $this->assertNotEmpty(array_filter($r['warnings'], fn ($w) => str_contains($w, 'no attendance record')));
    }

    public function test_missing_day_policy_paid_keeps_the_old_behaviour(): void
    {
        $this->payMissingDays();
        $e = $this->employee(30000);

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun());

        $this->assertEquals(0, $r['lop_days']);
        $this->assertEquals(30, $r['payable_days']);
    }

    public function test_mid_month_joiner_is_not_charged_for_days_before_joining(): void
    {
        $e = $this->employee(30000, ['date_of_joining' => '2026-06-16']);
        $this->presentOnWeekdays($e, 2026, 6, [], '2026-06-16');

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun());

        $this->assertEquals(0, $r['lop_days']);
        $this->assertEquals(15, $r['payable_days']);
        $this->assertEqualsWithDelta(15000, $r['gross_pay'], 0.01);
    }

    public function test_february_on_a_30_day_basis_with_one_unrecorded_day(): void
    {
        $e = $this->employee(30000);
        $this->presentOnWeekdays($e, 2026, 2, ['2026-02-10']);

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun(2));

        $this->assertEquals(1, $r['lop_days']);
        $this->assertEquals(29, $r['payable_days']);
        $this->assertEqualsWithDelta(29000, $r['gross_pay'], 0.01);
    }

    public function test_holidays_and_week_offs_are_never_missing_days(): void
    {
        \App\Models\Holiday::create(['branch_id' => $this->branch->id, 'name' => 'Festival', 'date' => '2026-06-10']);
        $e = $this->employee(30000);
        $this->presentOnWeekdays($e, 2026, 6, ['2026-06-10']);

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun());

        $this->assertEquals(0, $r['lop_days']);
    }

    // ── 2. stale runs and finalize checks ────────────────────────────────

    public function test_manual_attendance_edit_sends_a_processed_run_back_to_draft_and_finalize_refuses(): void
    {
        $this->payMissingDays();
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $admin = $this->admin();
        $e = $this->employee(20000);
        $run = $this->makeRun();

        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->assertSame('processed', $run->fresh()->status);

        $this->actingAs($hr, 'sanctum')->postJson('/api/attendance/manual', ['employee_id' => $e->id, 'date' => '2026-06-05', 'status' => 'absent'])->assertOk();
        $this->assertSame('draft', $run->fresh()->status);

        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Process it again'));
    }

    public function test_finalize_is_blocked_while_requests_for_the_month_are_pending(): void
    {
        $this->payMissingDays();
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $admin = $this->admin();
        $e = $this->employee(20000);
        $type = LeaveType::create(['branch_id' => $this->branch->id, 'name' => 'Casual', 'days_per_year' => 12, 'paid' => true]);
        Leave::create(['employee_id' => $e->id, 'leave_type_id' => $type->id, 'start_date' => '2026-06-15', 'end_date' => '2026-06-15', 'days' => 1, 'status' => 'pending']);
        $run = $this->makeRun();

        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")
            ->assertStatus(422)
            ->assertJsonPath('code', 'PENDING_REQUESTS')
            ->assertJsonPath('pending.0.type', 'leave')
            ->assertJsonPath('pending.0.employee_id', $e->id);
        $this->assertSame('processed', $run->fresh()->status);
    }

    public function test_finalize_is_blocked_by_negative_net_pay(): void
    {
        $this->payMissingDays();
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $admin = $this->admin();
        $e = $this->employee(10000);
        SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $this->c['canteen']->id, 'amount' => 15000, 'effective_from' => '2025-01-01']);
        $run = $this->makeRun();

        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")
            ->assertStatus(422)->assertJsonPath('code', 'NEGATIVE_NET_PAY');
    }

    // ── 5. maker / checker ───────────────────────────────────────────────

    public function test_the_user_who_processed_a_run_cannot_finalize_it_when_another_checker_exists(): void
    {
        $this->payMissingDays();
        $maker = $this->admin();
        $checker = $this->admin();
        $this->employee(20000);
        $run = $this->makeRun();

        $this->actingAs($maker, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->actingAs($maker, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'maker / checker'));
        $this->actingAs($checker, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")->assertOk();
        $this->assertSame('finalized', $run->fresh()->status);
    }

    public function test_a_single_finalizer_may_finalize_their_own_run_and_it_is_audit_logged(): void
    {
        $this->payMissingDays();
        $only = $this->admin();
        $this->employee(20000);
        $run = $this->makeRun();

        $this->actingAs($only, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->actingAs($only, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")->assertOk();

        $this->assertTrue(\Spatie\Activitylog\Models\Activity::where('subject_id', $run->id)->where('event', 'self_finalized')->exists());
    }

    public function test_the_owner_may_finalize_their_own_run_even_when_another_checker_exists(): void
    {
        $this->payMissingDays();
        $owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        $this->admin(); // another user who could finalize
        $this->employee(20000);
        $run = $this->makeRun();

        $this->actingAs($owner, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/run")->assertOk();
        $this->actingAs($owner, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")->assertOk();

        $this->assertSame('finalized', $run->fresh()->status);
        $this->assertTrue(\Spatie\Activitylog\Models\Activity::where('subject_id', $run->id)->where('event', 'self_finalized_owner')->exists());
    }

    // ── 3/4. locked months ───────────────────────────────────────────────

    public function test_overtime_into_a_finalized_month_is_refused(): void
    {
        $this->payMissingDays();
        $e = $this->employee(20000);
        $this->finalizedRun();
        $approver = $this->admin();
        ApprovalFlow::updateOrCreate(['branch_id' => $this->branch->id, 'module' => 'overtime'], ['steps_json' => [['step' => 1, 'approver_type' => 'branch_admin']]]);
        $ot = OvertimeRequest::create(['employee_id' => $e->id, 'date' => '2026-06-15', 'hours' => 2, 'reason' => 'Late delivery', 'status' => 'pending']);
        app(ApprovalWorkflowService::class)->submitForApproval($ot, 'overtime', $this->branch->id, $e->user);

        $this->actingAs($approver, 'sanctum')->postJson("/api/overtime-requests/{$ot->id}/approve")
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'June 2026'));
        $this->assertSame('pending', $ot->fresh()->status);
    }

    public function test_manual_attendance_edit_in_a_finalized_month_is_refused(): void
    {
        $this->payMissingDays();
        $e = $this->employee(20000);
        $this->finalizedRun();
        $hr = $this->makeUser('hr', $this->branch)['user'];

        $this->actingAs($hr, 'sanctum')->postJson('/api/attendance/manual', ['employee_id' => $e->id, 'date' => '2026-06-05', 'status' => 'present'])
            ->assertStatus(422);
    }

    public function test_manual_on_leave_needs_an_approved_leave(): void
    {
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $e = $this->employee(20000);

        $this->actingAs($hr, 'sanctum')->postJson('/api/attendance/manual', ['employee_id' => $e->id, 'date' => '2026-06-05', 'status' => 'on_leave'])
            ->assertStatus(422);

        $type = LeaveType::create(['branch_id' => $this->branch->id, 'name' => 'Casual', 'days_per_year' => 12, 'paid' => true]);
        Leave::create(['employee_id' => $e->id, 'leave_type_id' => $type->id, 'start_date' => '2026-06-05', 'end_date' => '2026-06-05', 'days' => 1, 'status' => 'approved']);
        $this->actingAs($hr, 'sanctum')->postJson('/api/attendance/manual', ['employee_id' => $e->id, 'date' => '2026-06-05', 'status' => 'on_leave'])
            ->assertOk();
    }

    // ── 6. duplicate pay across branches ─────────────────────────────────

    public function test_employee_paid_by_another_branch_is_not_paid_again_after_a_transfer(): void
    {
        $this->payMissingDays();
        $e = $this->employee(20000);
        $this->finalizedRun();

        $other = $this->makeBranch($this->branch->company, 'Kottayam');
        Employee::withoutGlobalScopes()->whereKey($e->id)->update(['branch_id' => $other->id]);
        $runB = $this->makeRun(6, 2026, $other);

        $this->assertFalse(app(PayrollRunService::class)->employeesFor($runB)->contains('id', $e->id));
    }

    // ── 10. loans, revisions, ESI, PT ────────────────────────────────────

    public function test_loan_instalment_is_capped_so_net_pay_never_goes_negative_and_the_rest_carries_forward(): void
    {
        $this->payMissingDays();
        $admin = $this->admin();
        $e = $this->employee(10000);
        $loan = app(LoanService::class)->create($e, ['type' => 'advance', 'principal' => 30000, 'tenure_months' => 1, 'start_month' => 6, 'start_year' => 2026], $admin);
        $run = $this->makeRun();

        app(PayrollRunService::class)->process($run, $admin);

        $slip = Payslip::where('payroll_run_id', $run->id)->where('employee_id', $e->id)->firstOrFail();
        $this->assertEquals(0, (float) $slip->net_pay);
        $this->assertEquals(10000, (float) LoanRecovery::where('employee_loan_id', $loan->id)->sum('amount'));
        $this->assertEquals(20000, app(LoanService::class)->outstanding($loan->fresh()));
    }

    public function test_loan_outstanding_ignores_recoveries_by_a_later_months_run(): void
    {
        $this->payMissingDays();
        $admin = $this->admin();
        $e = $this->employee(50000);
        $loan = app(LoanService::class)->create($e, ['type' => 'loan', 'principal' => 10000, 'tenure_months' => 2, 'start_month' => 6, 'start_year' => 2026], $admin);
        app(PayrollRunService::class)->process($this->makeRun(7), $admin);
        $this->assertEquals(5000, (float) LoanRecovery::where('employee_loan_id', $loan->id)->sum('amount'));

        // June, processed after July, still sees the full balance as of June.
        $this->assertEquals(10000, app(LoanService::class)->outstanding($loan->fresh(), $this->makeRun(6)));
    }

    public function test_mid_month_salary_revision_is_paid_by_effective_date(): void
    {
        $this->payMissingDays();
        $e = $this->employee(30000);
        SalaryStructure::where('employee_id', $e->id)->update(['effective_to' => '2026-06-14']);
        SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $this->c['basic']->id, 'amount' => 36000, 'effective_from' => '2026-06-15']);

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun());

        // 30,000 x 14/30 + 36,000 x 16/30
        $this->assertEqualsWithDelta(33200, $r['gross_pay'], 0.01);
    }

    public function test_esi_continues_to_the_end_of_the_contribution_period_after_an_increment(): void
    {
        $this->payMissingDays();
        StatutoryRule::create(['branch_id' => $this->branch->id, 'rule_type' => 'ESI', 'config_json' => config('statutory.esi'), 'is_active' => true, 'country' => 'IN']);
        $admin = $this->admin();
        $e = $this->employee(18000);
        app(PayrollRunService::class)->process($this->makeRun(4), $admin);

        SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $this->c['basic']->id, 'amount' => 24000, 'effective_from' => '2026-05-01']);
        $may = app(PayrollEngine::class)->compute($e->fresh('branch'), $this->makeRun(5));
        $this->assertGreaterThan(0, $may['esi_employee']);   // covered since April: continues to September

        $oct = app(PayrollEngine::class)->compute($e->fresh('branch'), $this->makeRun(10));
        $this->assertEquals(0, $oct['esi_employee']);       // new period, above the ceiling
    }

    public function test_kerala_leaver_before_the_pt_month_pays_half_yearly_pt_in_the_final_month(): void
    {
        $this->payMissingDays();
        StatutoryRule::create(['branch_id' => $this->branch->id, 'rule_type' => 'PT', 'config_json' => ['state' => 'Kerala'], 'is_active' => true, 'country' => 'IN']);
        $e = $this->employee(20000, ['status' => 'terminated', 'date_of_leaving' => '2026-06-20']);

        $r = app(PayrollEngine::class)->compute($e, $this->makeRun());

        // Earned 20,000 x 20/30 = 13,333 this half-year: slab 12,000-17,999 = 320
        $this->assertEquals(320, $r['professional_tax']);
    }

    // ── salary structure edits ───────────────────────────────────────────

    public function test_salary_structure_update_rejects_reversed_and_overlapping_dates(): void
    {
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $e = $this->employee(20000);
        SalaryStructure::where('employee_id', $e->id)->update(['effective_to' => '2026-03-31']);
        $new = SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $this->c['basic']->id, 'amount' => 22000, 'effective_from' => '2026-04-01']);

        $this->actingAs($hr, 'sanctum')->putJson("/api/salary-structures/{$new->id}", ['effective_from' => '2026-05-01', 'effective_to' => '2026-04-01'])->assertStatus(422);
        $this->actingAs($hr, 'sanctum')->putJson("/api/salary-structures/{$new->id}", ['effective_from' => '2026-03-01'])->assertStatus(422);
        $this->actingAs($hr, 'sanctum')->putJson("/api/salary-structures/{$new->id}", ['amount' => 23000])->assertOk();
    }

    public function test_from_gross_stores_rupees_for_a_fixed_hra_component(): void
    {
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $make = fn (array $a) => SalaryComponent::create(['branch_id' => $this->branch->id] + $a);
        $spl = $make(['name' => 'Special', 'code' => 'SPL', 'type' => 'earning', 'calculation_type' => 'fixed']);
        $hra = $make(['name' => 'HRA', 'code' => 'HRA', 'type' => 'earning', 'calculation_type' => 'fixed']);
        $e = $this->employee(10000);

        $this->actingAs($hr, 'sanctum')->postJson("/api/employees/{$e->id}/salary/from-gross", [
            'monthly_gross' => 30000, 'effective_from' => '2026-12-01', 'basic_percent' => 50, 'hra_percent' => 40,
        ])->assertOk();

        $this->assertEquals(6000, (float) SalaryStructure::where('employee_id', $e->id)->where('component_id', $hra->id)->value('amount')); // 40% of 15,000
        $this->assertTrue(SalaryStructure::where('employee_id', $e->id)->where('component_id', $spl->id)->exists());
    }

    public function test_bulk_salaries_split_each_gross_and_one_locked_person_does_not_stop_the_rest(): void
    {
        $this->payMissingDays();
        $make = fn (array $a) => SalaryComponent::create(['branch_id' => $this->branch->id, 'type' => 'earning', 'calculation_type' => 'fixed'] + $a);
        $make(['name' => 'Special', 'code' => 'SPL']);
        $make(['name' => 'HRA', 'code' => 'HRA']);
        $make(['name' => 'Conveyance', 'code' => 'CONV']);
        $locked = $this->employee(20000);
        $this->finalizedRun(); // June 2026: pays $locked
        $new = $this->makeUser('employee', $this->branch)['employee'];
        $raise = $this->makeUser('employee', $this->branch)['employee'];
        SalaryStructure::create(['employee_id' => $raise->id, 'component_id' => $this->c['basic']->id, 'amount' => 12000, 'effective_from' => '2025-01-01']);
        ['user' => $hr, 'employee' => $self] = $this->makeUser('hr', $this->branch);
        $elsewhere = $this->makeUser('employee', $this->makeBranch($this->branch->company, 'Other'))['employee'];

        $res = $this->actingAs($hr, 'sanctum')->postJson('/api/staff-salaries', ['effective_from' => '2026-06-01', 'lines' => [
            ['employee_id' => $new->id, 'monthly_gross' => 25000],
            ['employee_id' => $raise->id, 'monthly_gross' => 18500],
            ['employee_id' => $locked->id, 'monthly_gross' => 30000],
            ['employee_id' => $self->id, 'monthly_gross' => 90000],
            ['employee_id' => $elsewhere->id, 'monthly_gross' => 20000],
        ]])->assertOk();

        $this->assertSame([$new->id, $raise->id], $res->json('data.saved'));
        $this->assertSame([$locked->id, $self->id, $elsewhere->id], array_column($res->json('data.failed'), 'employee_id'));
        $this->assertStringContainsString('June 2026 is already finalized', $res->json('data.failed.0.message'));

        $current = fn (Employee $e) => SalaryStructure::with('component')->where('employee_id', $e->id)->whereNull('effective_to')->get()
            ->mapWithKeys(fn ($l) => [$l->component->code => (float) $l->amount])->all();
        // 25,000: basic 50% = 12,500; HRA 40% of it = 5,000; conveyance 1,600; the rest 5,900.
        $this->assertEquals(['BASIC' => 12500, 'HRA' => 5000, 'CONV' => 1600, 'SPL' => 5900], $current($new));
        // 18,500: basic 9,250 to the nearest 100 = 9,300; HRA 3,720; conveyance 1,600; the rest 3,880.
        $this->assertEquals(['BASIC' => 9300, 'HRA' => 3720, 'CONV' => 1600, 'SPL' => 3880], $current($raise));
        $this->assertSame('2026-05-31', SalaryStructure::where('employee_id', $raise->id)->where('amount', 12000)->first()->effective_to->toDateString());
        $this->assertEquals(['BASIC' => 20000], $current($locked));
        $this->assertSame(0, SalaryStructure::whereIn('employee_id', [$self->id, $elsewhere->id])->count());

        $staff = collect($this->getJson("/api/staff-salaries?branch_id={$this->branch->id}")->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(4, $staff[$new->id]['lines']);
        $this->assertFalse($staff[$self->id]['editable']);
        $this->assertFalse($staff->has($elsewhere->id));

        $this->getJson("/api/staff-salaries?branch_id={$elsewhere->branch_id}")->assertForbidden();
        $this->actingAs($new->user, 'sanctum')->getJson('/api/staff-salaries')->assertForbidden();
        $this->postJson('/api/staff-salaries', ['effective_from' => '2026-06-01', 'lines' => [['employee_id' => $raise->id, 'monthly_gross' => 99000]]])->assertForbidden();
    }

    public function test_salary_sheet_template_lists_staff_and_a_filled_one_is_read_without_saving(): void
    {
        ['user' => $hr, 'employee' => $self] = $this->makeUser('hr', $this->branch, true, ['employee_code' => 'HR1']);
        $asha = $this->makeUser('employee', $this->branch, true, ['employee_code' => '0012', 'first_name' => 'Asha', 'last_name' => 'Nair'])['employee'];
        $ravi = $this->makeUser('employee', $this->branch, true, ['employee_code' => 'E2', 'first_name' => 'Ravi'])['employee'];
        $this->makeUser('employee', $this->branch, true, ['employee_code' => 'E3']);
        $this->makeUser('employee', $this->branch, true, ['employee_code' => 'LEFT', 'status' => 'terminated']);
        $this->makeUser('employee', $this->makeBranch($this->branch->company, 'Other'), true, ['employee_code' => 'OTHER']);
        $upload = fn (string $name, string $content) => $this->post('/api/staff-salaries/read-file', [
            'branch_id' => $this->branch->id, 'file' => UploadedFile::fake()->createWithContent($name, $content),
        ], ['Accept' => 'application/json']);
        $this->actingAs($hr, 'sanctum');

        $template = $this->get("/api/staff-salaries/template?branch_id={$this->branch->id}")->assertOk()->getContent();
        $listed = array_values(iterator_to_array(EnquiryFile::rows(UploadedFile::fake()->createWithContent('t.xlsx', $template))));
        $this->assertSame(['Employee code', 'Name', 'Department', 'New monthly salary'], $listed[0]);
        $this->assertSame(['0012', 'Asha Nair'], array_slice($listed[1], 0, 2)); // the leading zeros survive
        $this->assertEqualsCanonicalizing(['0012', 'HR1', 'E2', 'E3'], array_column(array_slice($listed, 1), 0));
        $upload('t.xlsx', $template)->assertStatus(422)->assertJsonFragment(['message' => 'No salaries found. Fill in the “New monthly salary” column and upload the file again.']);

        $filled = Xlsx::build([
            ['Employee code', 'Name', 'New monthly salary'],
            ['0012', 'Asha', 25000],
            ['e2', 'Ravi', '₹1,25,000.50'],
            ['E3', 'Blank keeps the current salary', null],
            ['HR1', 'Own', 90000],
            ['OTHER', 'Another branch', 20000],
            ['LEFT', 'Gone', 20000],
            ['0012', 'Asha again', 99000],
            ['E3', 'Unclear', '25,50'],
        ]);
        $res = $upload('salaries.xlsx', $filled)->assertOk();
        $this->assertEquals([['employee_id' => $asha->id, 'monthly_gross' => 25000], ['employee_id' => $ravi->id, 'monthly_gross' => 125000.5]], $res->json('data.rows'));
        $this->assertSame([5, 6, 7, 8, 9], array_column($res->json('data.errors'), 'row'));
        $this->assertSame(0, SalaryStructure::whereIn('employee_id', [$asha->id, $ravi->id, $self->id])->count());

        $upload('s.csv', "Emp Code;Salary\nE2;18500\n")->assertOk()->assertJsonPath('data.rows.0.monthly_gross', 18500);
        $upload('s.csv', "Name,Amount\nRavi,18500\n")->assertStatus(422);
        $this->actingAs($ravi->user, 'sanctum');
        $upload('salaries.xlsx', $filled)->assertForbidden();
        $this->getJson('/api/staff-salaries/template')->assertForbidden();
    }

    // ── security #12 / reopen after export ───────────────────────────────

    public function test_bank_export_needs_sensitive_or_export_permission(): void
    {
        $this->payMissingDays();
        $this->branch->update(['salary_debit_account' => '68560500000008']);
        $this->employee(20000, ['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        $run = $this->finalizedRun();
        $hr = $this->makeUser('hr', $this->branch, false)['user'];

        $this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$run->id}/bank-export")->assertOk();

        Role::findByName('hr', 'web')->revokePermissionTo(['employees.sensitive', 'payroll.export']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($hr->fresh(), 'sanctum')->get("/api/payroll-runs/{$run->id}/bank-export")->assertForbidden();
    }

    public function test_reopening_after_a_bank_export_needs_a_reason(): void
    {
        $this->payMissingDays();
        $this->branch->update(['salary_debit_account' => '68560500000008']);
        $this->employee(20000, ['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        $run = $this->finalizedRun();
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->get("/api/payroll-runs/{$run->id}/bank-export")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/reopen")
            ->assertStatus(422)->assertJsonPath('code', 'BANK_FILE_EXPORTED');
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/reopen", ['reason' => 'Wrong incentive for one technician'])
            ->assertOk();
    }
}
