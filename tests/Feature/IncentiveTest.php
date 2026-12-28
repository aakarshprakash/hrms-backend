<?php

namespace Tests\Feature;

use App\Models\ApprovalAction;
use App\Models\ApprovalFlow;
use App\Models\Branch;
use App\Models\Incentive;
use App\Models\PayrollRun;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Services\Payroll\PayrollEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** HR enters a month's incentives; the branch's "incentive" flow approves them; payroll pays the approved ones. */
class IncentiveTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private SalaryComponent $incentive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany('Grand Motors'), 'Chakkarakkal');
        $this->branch->update(['payroll_days_in_month' => 30]);
        $this->incentive = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Sales Incentive', 'code' => 'INC',
            'type' => 'earning', 'calculation_type' => 'fixed', 'prorate' => false, 'is_variable' => true]);
    }

    private function flow(array $types): void
    {
        ApprovalFlow::updateOrCreate(['branch_id' => $this->branch->id, 'module' => 'incentive'], [
            'steps_json' => collect($types)->values()->map(fn ($t, $i) => ['step' => $i + 1, 'approver_type' => $t])->all(),
        ]);
    }

    public function test_hr_enters_incentives_the_branch_head_approves_and_payroll_pays_them(): void
    {
        $this->flow(['hr', 'branch_admin']);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $staff = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2025-01-01']);
        $other = $this->makeUser('employee', $this->branch)['employee'];
        $basic = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Basic', 'code' => 'BASIC', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true]);
        SalaryStructure::create(['employee_id' => $staff['employee']->id, 'component_id' => $basic->id, 'amount' => 15000, 'effective_from' => '2025-01-01']);

        $payload = ['year' => 2026, 'month' => 6, 'component_id' => $this->incentive->id, 'lines' => [
            ['employee_id' => $staff['employee']->id, 'quantity' => 4, 'rate' => 500, 'note' => '4 bikes sold'],
            ['employee_id' => $other->id, 'amount' => 750],
        ]];

        $this->actingAs($staff['user'], 'sanctum')->postJson('/api/incentives', $payload)->assertForbidden();
        $this->actingAs($hr, 'sanctum')->postJson('/api/incentives', $payload)->assertCreated()->assertJsonPath('created', 2);

        // The HR step is the submitter's own, so it moves up: only the Branch Head is left.
        $ids = Incentive::orderBy('id')->pluck('id')->all();
        $this->assertSame(['branch_admin'], ApprovalAction::where('requestable_type', Incentive::class)->where('requestable_id', $ids[0])->pluck('approver_type')->all());
        $this->assertEquals(2000, Incentive::find($ids[0])->amount);

        $this->actingAs($hr, 'sanctum')->postJson('/api/incentives/approve-all', ['ids' => $ids])->assertOk()->assertJsonPath('approved', 0);
        $this->actingAs($head, 'sanctum')->getJson('/api/approvals')->assertOk()->assertJsonCount(2, 'data.incentive');
        $this->actingAs($head, 'sanctum')->getJson("/api/incentives?branch_id={$this->branch->id}&year=2026&month=6")
            ->assertOk()->assertJsonPath('data.0.can_decide', true)->assertJsonPath('totals.pending', 2750);
        $this->actingAs($head, 'sanctum')->postJson('/api/incentives/approve-all', ['ids' => $ids])->assertOk()->assertJsonPath('approved', 2);

        // An approved line is part of payroll and can't be deleted.
        $this->actingAs($hr, 'sanctum')->deleteJson("/api/incentives/{$ids[0]}")->assertStatus(422);

        $run = PayrollRun::create(['branch_id' => $this->branch->id, 'month' => 6, 'year' => 2026]);
        $earned = collect(app(PayrollEngine::class)->compute($staff['employee']->fresh('branch'), $run)['breakdown_json']['earnings'])->keyBy('code');
        $this->assertEquals(2000, $earned['INC']['earned']);
        $this->assertSame('incentive', $earned['INC']['kind']);
    }

    public function test_a_rejected_line_is_not_paid_and_can_be_removed(): void
    {
        $this->flow(['branch_admin']);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $staff = $this->makeUser('employee', $this->branch)['employee'];

        $this->actingAs($hr, 'sanctum')->postJson('/api/incentives', ['year' => 2026, 'month' => 6, 'component_id' => $this->incentive->id,
            'lines' => [['employee_id' => $staff->id, 'amount' => 1000]]])->assertCreated();
        $id = Incentive::sole()->id;

        $this->actingAs($head, 'sanctum')->postJson("/api/incentives/{$id}/reject", ['note' => 'Wrong month'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->actingAs($head, 'sanctum')->postJson("/api/incentives/{$id}/approve")->assertStatus(422);
        $this->actingAs($hr, 'sanctum')->deleteJson("/api/incentives/{$id}")->assertOk();
        $this->assertSame(0, Incentive::count());
    }

    public function test_a_batch_sends_each_approver_one_summary(): void
    {
        $this->flow(['branch_admin', 'tenant_admin']);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        $a = $this->makeUser('employee', $this->branch)['employee'];
        $b = $this->makeUser('employee', $this->branch)['employee'];

        $this->actingAs($hr, 'sanctum')->postJson('/api/incentives', ['year' => 2026, 'month' => 6, 'component_id' => $this->incentive->id,
            'lines' => [['employee_id' => $a->id, 'amount' => 1000], ['employee_id' => $b->id, 'amount' => 500]]])->assertCreated();

        $notes = $head->fresh()->notifications()->get();
        $this->assertCount(1, $notes);
        $this->assertSame('incentive.batch_submitted', $notes->first()->data['event']);
        $this->assertStringContainsString('2 incentive lines for June 2026 (Sales Incentive)', $notes->first()->data['body']);
        $this->assertSame(0, $owner->fresh()->notifications()->count()); // not their step yet

        // Approving both moves them to the Owner: one summary again, not one per line.
        $ids = Incentive::pluck('id')->all();
        $this->actingAs($head, 'sanctum')->postJson('/api/incentives/approve-all', ['ids' => $ids])->assertOk()->assertJsonPath('approved', 2);
        $this->assertSame(['incentive.batch_submitted'], $owner->fresh()->notifications()->get()->pluck('data.event')->all());
    }

    public function test_lines_must_be_in_the_components_branch(): void
    {
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $elsewhere = $this->makeUser('employee', $this->makeBranch($this->branch->company, 'Sreekandapuram'))['employee'];

        $this->actingAs($hr, 'sanctum')->postJson('/api/incentives', ['year' => 2026, 'month' => 6, 'component_id' => $this->incentive->id,
            'lines' => [['employee_id' => $elsewhere->id, 'amount' => 1000]]])->assertStatus(422);
    }
}
