<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\PayrollGroup;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Payroll groups (pay part of a branch in its own run), stuck runs, the salary register and month-on-month variance. */
class PayrollGroupsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    /** @var array<string, Employee> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-20 10:00:00', 'UTC'));

        $this->branch = $this->makeBranch($this->makeCompany('Group Motors'));
        $this->branch->update(['payroll_days_in_month' => 30]);
        $this->branch->update(['attendance_settings' => array_merge($this->branch->attendance_settings ?? [], ['missing_day_policy' => 'paid'])]); // not about attendance gaps: unrecorded days are paid
        $this->admin = $this->makeUser('tenant_admin', $this->branch, false)['user'];

        $basic = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Basic', 'code' => 'BASIC', 'type' => 'earning',
            'calculation_type' => 'fixed', 'is_basic' => true]);
        foreach (['Asha' => 20000, 'Bala' => 15000, 'Chitra' => 12000] as $name => $amount) {
            $e = $this->makeUser('employee', $this->branch, true, ['first_name' => $name, 'date_of_joining' => '2025-01-01'])['employee'];
            SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $basic->id, 'amount' => $amount, 'effective_from' => '2025-01-01']);
            $this->staff[$name] = $e;
        }
    }

    private function api(): self
    {
        return $this->actingAs($this->admin, 'sanctum');
    }

    private function group(string $name, array $members): int
    {
        $id = $this->api()->postJson('/api/payroll-groups', ['branch_id' => $this->branch->id, 'name' => $name])->assertCreated()->json('data.id');
        if ($members) {
            $this->api()->postJson("/api/payroll-groups/{$id}/members", ['employee_ids' => array_map(fn ($n) => $this->staff[$n]->id, $members)])->assertOk();
        }

        return $id;
    }

    private function openRun(array $body): int
    {
        return $this->api()->postJson('/api/payroll-runs', $body + ['branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026])
            ->assertCreated()->json('data.id');
    }

    private function names(int $runId): array
    {
        return Payslip::where('payroll_run_id', $runId)->with('employee')->get()->pluck('employee.first_name')->sort()->values()->all();
    }

    public function test_each_group_is_paid_in_its_own_run_and_nobody_twice(): void
    {
        $workshop = $this->group('Workshop', ['Asha', 'Bala']);
        $this->assertSame(2, PayrollGroup::find($workshop)->employees()->count());

        $w = $this->openRun(['scope' => 'group', 'payroll_group_id' => $workshop]);
        $this->assertSame('Workshop', PayrollRun::find($w)->scope_label);
        $this->api()->postJson("/api/payroll-runs/{$w}/run")->assertOk();
        $this->assertSame(['Asha', 'Bala'], $this->names($w));

        // Same group, same month: refused. All employees next to group runs: refused.
        $this->api()->postJson('/api/payroll-runs', ['branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026, 'scope' => 'group', 'payroll_group_id' => $workshop])
            ->assertStatus(422);
        $this->api()->postJson('/api/payroll-runs', ['branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This month is already being paid by group: Workshop. Add a run for the remaining group(s) instead.']);

        // Bala moves to a new group mid-month: the second group's run doesn't pay him again.
        $office = $this->group('Office', ['Bala']);
        $o = $this->openRun(['scope' => 'group', 'payroll_group_id' => $office]);
        $this->api()->postJson("/api/payroll-runs/{$o}/run")->assertOk();
        $this->assertSame([], $this->names($o));

        // Everyone in no group: Chitra.
        $u = $this->openRun(['scope' => 'ungrouped']);
        $this->api()->postJson("/api/payroll-runs/{$u}/run")->assertOk();
        $this->assertSame(['Chitra'], $this->names($u));
        $this->assertSame(3, Payslip::count());

        // A group that has been paid can't be deleted (archive it); an unused one can.
        $this->api()->deleteJson("/api/payroll-groups/{$workshop}")->assertStatus(422);
        $spare = $this->group('Spare', []);
        $this->api()->deleteJson("/api/payroll-groups/{$spare}")->assertOk();

        $list = $this->api()->getJson('/api/payroll-groups')->assertOk();
        $this->assertSame('processed', collect($list->json('data'))->firstWhere('name', 'Workshop')['latest_run']['status']);
    }

    public function test_groups_belong_to_one_branch(): void
    {
        $other = $this->makeBranch($this->branch->company, 'Workshop branch');
        $far = $this->makeUser('employee', $other, true)['employee'];
        $g = $this->group('Office', []);

        $this->api()->postJson("/api/payroll-groups/{$g}/members", ['employee_ids' => [$far->id]])->assertStatus(422);
        $this->api()->putJson("/api/employees/{$far->id}", ['payroll_group_id' => $g])->assertStatus(422)->assertJsonValidationErrors('payroll_group_id');

        // Moving branch drops the old branch's group.
        $this->api()->postJson("/api/payroll-groups/{$g}/members", ['employee_ids' => [$this->staff['Asha']->id]])->assertOk();
        $this->staff['Asha']->fresh()->update(['branch_id' => $other->id]);
        $this->assertNull($this->staff['Asha']->fresh()->payroll_group_id);
    }

    public function test_a_run_stuck_in_processing_can_be_reprocessed_or_deleted(): void
    {
        $id = $this->openRun([]);
        PayrollRun::whereKey($id)->update(['status' => 'processing', 'updated_at' => now()->subMinutes(2)]);

        // Still genuinely running: clear refusal, not "finalized".
        $this->api()->deleteJson("/api/payroll-runs/{$id}")->assertStatus(409);
        $this->api()->postJson("/api/payroll-runs/{$id}/run")->assertStatus(409);

        // Interrupted (a PHP time limit killed it): process again, or delete.
        PayrollRun::whereKey($id)->update(['updated_at' => now()->subMinutes(30)]);
        $this->assertTrue(PayrollRun::find($id)->is_stuck);
        $this->api()->postJson("/api/payroll-runs/{$id}/run")->assertOk();
        $this->assertSame('processed', PayrollRun::find($id)->status);

        PayrollRun::whereKey($id)->update(['status' => 'processing', 'updated_at' => now()->subMinutes(30)]);
        $this->api()->deleteJson("/api/payroll-runs/{$id}")->assertOk();
        $this->assertSame(0, Payslip::count());
    }

    public function test_draft_and_processed_runs_delete_and_finalized_ones_explain_why_not(): void
    {
        $id = $this->openRun([]);
        $this->api()->deleteJson("/api/payroll-runs/{$id}")->assertOk();

        $id = $this->openRun([]);
        $this->api()->postJson("/api/payroll-runs/{$id}/run")->assertOk();
        $this->api()->postJson("/api/payroll-runs/{$id}/finalize")->assertOk();
        $this->api()->deleteJson("/api/payroll-runs/{$id}")->assertStatus(422)
            ->assertJsonFragment(['message' => 'A finalized payroll run can’t be deleted. Reopen it first, then delete it.']);
        $this->api()->postJson("/api/payroll-runs/{$id}/reopen")->assertOk();
        $this->api()->deleteJson("/api/payroll-runs/{$id}")->assertOk();
    }

    public function test_register_and_variance(): void
    {
        $july = $this->openRun(['month' => 7]);
        $this->api()->postJson("/api/payroll-runs/{$july}/run")->assertOk();
        $aug = $this->openRun([]);
        $this->api()->postJson("/api/payroll-runs/{$aug}/run")->assertOk();

        $csv = $this->api()->get("/api/payroll-runs/{$aug}/register")->assertOk()->streamedContent();
        $this->assertStringContainsString('Employee Code', $csv);
        $this->assertStringContainsString('Basic', $csv);
        $this->assertSame(4, substr_count(trim($csv), "\n") + 1); // header + 3 employees

        $variance = $this->api()->getJson("/api/payroll-runs/{$aug}/variance")->assertOk();
        $this->assertSame(['month' => 7, 'year' => 2026], $variance->json('data.previous_period'));
        $this->assertEquals(20000, $variance->json('data.employees.' . $this->staff['Asha']->id . '.net'));
    }

    public function test_employee_list_filters_by_group_and_device_code_and_runs_by_month(): void
    {
        $office = $this->group('Office', ['Asha']);
        $this->staff['Bala']->update(['biometric_emp_code' => 'DEV-42']);

        $ids = fn (array $q) => collect($this->api()->getJson('/api/employees?' . http_build_query($q + ['branch_id' => $this->branch->id, 'status' => 'active']))
            ->assertOk()->json('data'))->pluck('first_name')->sort()->values()->all();

        $this->assertSame(['Asha'], $ids(['payroll_group_id' => $office]));
        $this->assertNotContains('Asha', $ids(['payroll_group_id' => 'none']));
        $this->assertSame(['Bala'], $ids(['biometric' => 'mapped']));
        $this->assertNotContains('Bala', $ids(['biometric' => 'unmapped']));
        $this->assertSame(['Bala'], $ids(['search' => 'DEV-42']));

        $row = collect($this->api()->getJson('/api/employees?payroll_group_id=' . $office)->json('data'))->first();
        $this->assertSame('Office', $row['payroll_group']['name']);

        $aug = $this->openRun([]);
        $this->openRun(['month' => 7]);
        $this->assertSame([$aug], collect($this->api()->getJson('/api/payroll-runs?year=2026&month=8')->json('data'))->pluck('id')->all());
    }

    public function test_only_payroll_managers_change_someones_payroll_group(): void
    {
        $office = $this->group('Office', []);
        ['user' => $hr] = $this->makeUser('hr', $this->branch, false);
        $hr->roles->first()->revokePermissionTo('payroll.manage');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $bala = $this->staff['Bala'];
        $this->actingAs($hr->fresh(), 'sanctum')->putJson("/api/employees/{$bala->id}", ['payroll_group_id' => $office, 'notes' => 'checked'])->assertOk();
        $this->assertNull($bala->fresh()->payroll_group_id);
        $this->assertSame('checked', $bala->fresh()->notes);

        $this->api()->putJson("/api/employees/{$bala->id}", ['payroll_group_id' => $office])->assertOk();
        $this->assertSame($office, $bala->fresh()->payroll_group_id);
    }
}
