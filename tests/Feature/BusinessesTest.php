<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Company;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\StatutoryRule;
use App\Models\User;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One group account, several legal entities (businesses): statutory identity
 * per business, PF files that never mix establishments, business_id
 * filtering that never widens access, and the owner dashboard.
 */
class BusinessesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Business $grand;

    private Business $legacy;

    private Branch $chak;

    private Branch $legacyBranch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany('Grand Group');
        $this->company->update(['statutory' => ['pan' => 'AAACG1234K', 'tan' => 'BLRG12345A', 'pf_establishment_code' => 'KRKCH0000001000']]);

        $this->grand = Business::create(['company_id' => $this->company->id, 'name' => 'Grand Motors', 'pf_establishment_code' => 'KRKCH0012345000', 'tan' => 'BLRG54321B']);
        $this->legacy = Business::create(['company_id' => $this->company->id, 'name' => 'Legacy Motors', 'pf_establishment_code' => 'KRKCH0099999000']);

        $this->chak = $this->makeBranch($this->company, 'Chakkarakkal');
        $this->legacyBranch = $this->makeBranch($this->company, 'Legacy Kannur');
        $this->chak->update(['business_id' => $this->grand->id]);
        $this->legacyBranch->update(['business_id' => $this->legacy->id]);

        $this->owner = $this->makeUser('tenant_admin', $this->chak, false)['user'];
    }

    /** Payroll set-up for a branch and one paid employee; returns the employee. */
    private function staff(Branch $branch, string $uan, int $basic = 15000): Employee
    {
        $branch->update(['payroll_days_in_month' => 30, 'attendance_settings' => ['missing_day_policy' => 'paid']]);
        $component = SalaryComponent::firstOrCreate(['branch_id' => $branch->id, 'code' => 'BASIC'],
            ['name' => 'Basic', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true, 'pf_applicable' => true]);
        StatutoryRule::firstOrCreate(['branch_id' => $branch->id, 'rule_type' => 'PF'], ['config_json' => config('statutory.pf'), 'is_active' => true, 'country' => 'IN']);

        $employee = $this->makeUser('employee', $branch, true, ['date_of_joining' => '2025-01-01', 'uan' => $uan])['employee'];
        SalaryStructure::create(['employee_id' => $employee->id, 'component_id' => $component->id, 'amount' => $basic, 'effective_from' => '2025-01-01']);

        return $employee;
    }

    private function finalizeJune(Branch $branch): PayrollRun
    {
        $hr = $this->makeUser('hr', $branch, false)['user'];
        $admin = $this->makeUser('branch_admin', $branch, false)['user'];
        $service = app(PayrollRunService::class);
        $run = PayrollRun::create(['branch_id' => $branch->id, 'month' => 6, 'year' => 2026]);
        $service->process($run, $hr);

        return $service->finalize($run->fresh(), $admin);
    }

    public function test_backfill_creates_one_business_per_company_and_links_its_branches(): void
    {
        $solo = $this->makeCompany('Solo Motors');
        $solo->update(['legal_name' => 'Solo Motors Pvt Ltd', 'statutory' => ['pan' => 'AAACS1234K', 'pf_establishment_code' => 'KRKCH0011111000', 'esi_employer_code' => '12345678901234567']]);
        $a = $this->makeBranch($solo, 'Solo A');
        $b = $this->makeBranch($solo, 'Solo B');

        $migration = require database_path('migrations/2026_12_22_200000_create_businesses_table.php');
        $migration->backfill();
        $migration->backfill(); // idempotent

        $businesses = Business::where('company_id', $solo->id)->get();
        $this->assertCount(1, $businesses);
        $this->assertSame('Solo Motors', $businesses[0]->name);
        $this->assertSame('Solo Motors Pvt Ltd', $businesses[0]->legal_name);
        $this->assertSame('AAACS1234K', $businesses[0]->pan);
        $this->assertSame('KRKCH0011111000', $businesses[0]->pf_establishment_code);
        $this->assertSame('12345678901234567', $businesses[0]->esi_employer_code);
        $this->assertSame($businesses[0]->id, $a->fresh()->business_id);
        $this->assertSame($businesses[0]->id, $b->fresh()->business_id);
        $this->assertSame(2, Business::where('company_id', $this->company->id)->count()); // existing businesses untouched
    }

    public function test_statutory_identity_uses_business_fields_and_falls_back_to_company(): void
    {
        $identity = $this->chak->fresh()->statutoryIdentity();
        $this->assertSame('Grand Motors', $identity->name);
        $this->assertSame('KRKCH0012345000', $identity->statutory['pf_establishment_code']);
        $this->assertSame('BLRG54321B', $identity->statutory['tan']);
        $this->assertSame('AAACG1234K', $identity->statutory['pan']); // not set on the business: company's

        $legacy = $this->legacyBranch->fresh()->statutoryIdentity();
        $this->assertSame('Legacy Motors', $legacy->legal_name);
        $this->assertSame('KRKCH0099999000', $legacy->statutory['pf_establishment_code']);

        $loose = $this->makeBranch($this->company, 'No business yet');
        $this->assertSame('Grand Group', $loose->statutoryIdentity()->name);
        $this->assertSame('KRKCH0000001000', $loose->statutoryIdentity()->statutory['pf_establishment_code']);
    }

    public function test_pf_ecr_never_mixes_businesses_and_carries_each_establishment_code(): void
    {
        $this->staff($this->chak, '100900000001');
        $this->staff($this->legacyBranch, '100900000002');
        $this->finalizeJune($this->chak);
        $this->finalizeJune($this->legacyBranch);
        $query = 'year=2026&month=6';

        $this->actingAs($this->owner, 'sanctum')->get("/api/compliance/pf-ecr/download?{$query}")->assertStatus(422);
        $this->actingAs($this->owner, 'sanctum')->get("/api/compliance/esi/download?{$query}")->assertStatus(422);

        $grand = $this->actingAs($this->owner, 'sanctum')->get("/api/compliance/pf-ecr/download?{$query}&business_id={$this->grand->id}")->assertOk();
        $this->assertStringContainsString('ECR_KRKCH0012345000_202606', $grand->headers->get('Content-Disposition'));
        $content = $grand->streamedContent();
        $this->assertStringContainsString('100900000001', $content);
        $this->assertStringNotContainsString('100900000002', $content);

        $legacy = $this->actingAs($this->owner, 'sanctum')->get("/api/compliance/pf-ecr/download?{$query}&business_id={$this->legacy->id}")->assertOk();
        $this->assertStringContainsString('ECR_KRKCH0099999000_202606', $legacy->headers->get('Content-Disposition'));
        $this->assertStringContainsString('100900000002', $legacy->streamedContent());

        // A single branch is one business too.
        $this->actingAs($this->owner, 'sanctum')->get("/api/compliance/pf-ecr/download?{$query}&branch_id={$this->chak->id}")->assertOk();
    }

    public function test_business_id_filters_lists_to_that_business(): void
    {
        $g = $this->staff($this->chak, '100900000011');
        $l = $this->staff($this->legacyBranch, '100900000012');

        $ids = collect($this->actingAs($this->owner, 'sanctum')->getJson("/api/employees?business_id={$this->legacy->id}")->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($l->id));
        $this->assertFalse($ids->contains($g->id));

        $all = collect($this->actingAs($this->owner, 'sanctum')->getJson('/api/employees')->json('data'))->pluck('id');
        $this->assertTrue($all->contains($g->id) && $all->contains($l->id));
    }

    public function test_branch_scoped_user_cannot_reach_another_business_through_business_id(): void
    {
        $this->staff($this->chak, '100900000021');
        $l = $this->staff($this->legacyBranch, '100900000022');
        $admin = $this->makeUser('branch_admin', $this->chak, false)['user'];

        $ids = collect($this->actingAs($admin, 'sanctum')->getJson("/api/employees?business_id={$this->legacy->id}")->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($l->id));
        $this->assertCount(0, $ids);

        $this->actingAs($admin, 'sanctum')->getJson("/api/dashboard/owner?business_id={$this->legacy->id}")->assertForbidden();
    }

    public function test_owner_dashboard_shape_and_authorization(): void
    {
        $hr = $this->makeUser('hr', $this->chak, false)['user'];
        $this->actingAs($hr, 'sanctum')->getJson('/api/dashboard/owner')->assertForbidden();

        $row = ['headcount' => ['active', 'joiners', 'exits'], 'today' => ['present', 'absent', 'on_leave', 'late', 'not_punched'],
            'month' => ['attendance_pct', 'lop_days', 'single_punch_days'], 'salary' => ['gross', 'net', 'employer_pf', 'employer_esi', 'pt'],
            'pending' => ['leave', 'overtime', 'regularization', 'salary_advance', 'incentive', 'total', 'oldest_days']];

        $this->actingAs($this->owner, 'sanctum')->getJson('/api/dashboard/owner')->assertOk()->assertJsonStructure(['data' => [
            'month', 'today', 'totals' => $row,
            'businesses' => [['id', 'name', 'totals' => $row, 'trend' => [['month', 'gross']], 'branches' => [['id', 'name'] + $row]]],
        ]])->assertJsonCount(2, 'data.businesses')->assertJsonCount(6, 'data.businesses.0.trend');

        $this->actingAs($this->owner, 'sanctum')->getJson("/api/dashboard/owner?business_id={$this->legacy->id}")
            ->assertOk()->assertJsonCount(1, 'data.businesses')->assertJsonPath('data.businesses.0.name', 'Legacy Motors');
    }

    public function test_owner_dashboard_aggregates_a_small_fixture(): void
    {
        $a = $this->staff($this->chak, '100900000031', 20000);
        $b = $this->staff($this->chak, '100900000032', 10000);
        $this->staff($this->legacyBranch, '100900000033');
        $this->makeUser('employee', $this->legacyBranch, true, ['status' => 'inactive', 'date_of_joining' => '2026-06-03', 'date_of_leaving' => '2026-06-20']);
        $run = $this->finalizeJune($this->chak);

        // June attendance for $a: present, absent, half day with a single punch.
        Attendance::create(['employee_id' => $a->id, 'date' => '2026-06-10', 'status' => 'present', 'check_in' => '2026-06-10 09:00:00']);
        Attendance::create(['employee_id' => $a->id, 'date' => '2026-06-11', 'status' => 'absent']);
        Attendance::create(['employee_id' => $a->id, 'date' => '2026-06-12', 'status' => 'half_day', 'check_in' => '2026-06-12 09:00:00', 'anomaly' => Attendance::SINGLE_PUNCH]);
        // Today: $a in late, $b on leave.
        $today = now('UTC')->toDateString();
        Attendance::create(['employee_id' => $a->id, 'date' => $today, 'status' => 'late', 'check_in' => now('UTC'), 'late_by_minutes' => 12]);
        Attendance::create(['employee_id' => $b->id, 'date' => $today, 'status' => 'on_leave']);
        OvertimeRequest::create(['employee_id' => $b->id, 'date' => '2026-06-15', 'hours' => 2, 'status' => 'pending']);

        $data = $this->actingAs($this->owner, 'sanctum')->getJson('/api/dashboard/owner?month=2026-06')->assertOk()->json('data');
        $grand = collect($data['businesses'])->firstWhere('name', 'Grand Motors');
        $chak = collect($grand['branches'])->firstWhere('id', $this->chak->id);

        $this->assertSame(2, $chak['headcount']['active']);
        $this->assertSame(['present' => 1, 'absent' => 0, 'on_leave' => 1, 'late' => 1, 'not_punched' => 0], $chak['today']);
        $this->assertEquals(50.0, $chak['month']['attendance_pct']); // 1.5 of 3
        $this->assertEquals(1.5, $chak['month']['lop_days']);
        $this->assertSame(1, $chak['month']['single_punch_days']);
        $this->assertEquals((float) Payslip::where('payroll_run_id', $run->id)->sum('gross_pay'), $chak['salary']['gross']);
        $this->assertEquals((float) Payslip::where('payroll_run_id', $run->id)->sum('net_pay'), $chak['salary']['net']);
        $this->assertSame(1, $chak['pending']['overtime']);
        $this->assertSame(1, $chak['pending']['total']);
        $this->assertSame(0, $chak['pending']['oldest_days']);
        $this->assertEquals($chak['salary']['gross'], collect($grand['trend'])->firstWhere('month', '2026-06')['gross']);

        $legacy = collect($data['businesses'])->firstWhere('name', 'Legacy Motors');
        $this->assertSame(1, $legacy['totals']['headcount']['joiners']);
        $this->assertSame(1, $legacy['totals']['headcount']['exits']);
        $this->assertSame(0.0, (float) $legacy['totals']['salary']['gross']); // Legacy's June isn't run

        $this->assertSame(3, $data['totals']['headcount']['active']);
        $this->assertSame(1, $data['totals']['pending']['total']);
        // A request raised today is 0 days old in every total, not "nothing waiting" (null).
        $this->assertSame(0, $grand['totals']['pending']['oldest_days']);
        $this->assertSame(0, $data['totals']['pending']['oldest_days']);
    }

    public function test_owner_dashboard_names_branches_by_company_when_no_businesses_are_set_up(): void
    {
        $solo = $this->makeCompany('Solo Traders');
        $a = $this->makeBranch($solo, 'Main road');
        $this->makeBranch($solo, 'Market');
        $owner = $this->makeUser('tenant_admin', $a, false)['user'];

        $data = $this->actingAs($owner, 'sanctum')->getJson('/api/dashboard/owner')->assertOk()->json('data');
        $this->assertCount(1, $data['businesses']);
        $this->assertSame('Solo Traders', $data['businesses'][0]['name']);
        $this->assertCount(2, $data['businesses'][0]['branches']);

        // Mixed: once a business exists, the leftovers are labelled as such.
        $biz = Business::create(['company_id' => $solo->id, 'name' => 'Solo Retail']);
        $a->update(['business_id' => $biz->id]);
        $names = collect($this->actingAs($owner, 'sanctum')->getJson('/api/dashboard/owner')->json('data.businesses'))->pluck('name')->all();
        $this->assertSame(['Branches not in a business', 'Solo Retail'], $names);
    }
}
