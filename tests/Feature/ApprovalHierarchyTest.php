<?php

namespace Tests\Feature;

use App\Models\ApprovalAction;
use App\Models\ApprovalFlow;
use App\Models\Branch;
use App\Models\EmployeeExit;
use App\Models\EmployeeLoan;
use App\Models\OvertimeRequest;
use App\Models\SalaryAdvanceRequest;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner -> Branch Head -> HR -> Staff: the configured steps are enforced in
 * order (only the Owner may skip one), steps at or below the requester's own
 * level are skipped, and a step nobody holds moves up instead of stalling.
 */
class ApprovalHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany('Grand Motors'), 'Chakkarakkal');
    }

    private function flow(string $module, array $types): void
    {
        ApprovalFlow::updateOrCreate(['branch_id' => $this->branch->id, 'module' => $module], [
            'steps_json' => collect($types)->values()->map(fn ($t, $i) => ['step' => $i + 1, 'approver_type' => $t])->all(),
        ]);
    }

    private function overtime(array $actor): int
    {
        return $this->actingAs($actor['user'], 'sanctum')->postJson('/api/overtime-requests', [
            'employee_id' => $actor['employee']->id, 'date' => now()->subDay()->toDateString(), 'hours' => 2,
        ])->assertCreated()->json('data.id');
    }

    private function steps(string $class, int $id): array
    {
        return ApprovalAction::where('requestable_type', $class)->where('requestable_id', $id)
            ->orderBy('step_number')->pluck('approver_type')->all();
    }

    public function test_branch_head_cannot_skip_the_hr_step_but_the_owner_can(): void
    {
        $this->flow('overtime', ['hr', 'branch_admin']);
        $staff = $this->makeUser('employee', $this->branch);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];

        $id = $this->overtime($staff);
        $this->actingAs($head, 'sanctum')->postJson("/api/overtime-requests/{$id}/approve")->assertForbidden();
        $this->actingAs($hr, 'sanctum')->postJson("/api/overtime-requests/{$id}/approve")->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/overtime-requests/{$id}/approve")->assertOk();
        $this->assertSame('approved', OvertimeRequest::find($id)->status);

        $id2 = $this->overtime($staff);
        $this->actingAs($owner, 'sanctum')->postJson("/api/overtime-requests/{$id2}/approve")->assertOk();
        $this->actingAs($owner, 'sanctum')->postJson("/api/overtime-requests/{$id2}/approve")->assertOk();
        $this->assertSame('approved', OvertimeRequest::find($id2)->status);
    }

    public function test_hr_request_skips_the_hr_step_and_branch_head_request_goes_to_the_owner(): void
    {
        $this->flow('overtime', ['hr', 'branch_admin']);
        $this->makeUser('hr', $this->branch, false);
        $this->makeUser('tenant_admin', $this->branch, false);
        $hr = $this->makeUser('hr', $this->branch);
        $head = $this->makeUser('branch_admin', $this->branch);

        $this->assertSame(['branch_admin'], $this->steps(OvertimeRequest::class, $this->overtime($hr)));
        $this->assertSame(['tenant_admin'], $this->steps(OvertimeRequest::class, $this->overtime($head)));
    }

    public function test_a_step_nobody_holds_moves_up(): void
    {
        $this->flow('overtime', ['hr']);
        $this->makeUser('branch_admin', $this->branch, false); // no HR in this branch
        $staff = $this->makeUser('employee', $this->branch);

        $this->assertSame(['branch_admin'], $this->steps(OvertimeRequest::class, $this->overtime($staff)));
    }

    public function test_manager_sits_between_hr_and_branch_admin(): void
    {
        $this->flow('overtime', ['hr', 'branch_admin']);
        $this->makeUser('hr', $this->branch, false);
        $this->makeUser('branch_admin', $this->branch, false);

        // A Manager's own request skips the HR step.
        $manager = $this->makeUser('manager', $this->branch);
        $this->assertSame(['branch_admin'], $this->steps(OvertimeRequest::class, $this->overtime($manager)));

        // With no HR in the branch, the HR step goes to the employee's reporting manager first.
        $this->flow('overtime', ['hr']);
        \App\Models\User::role('hr')->update(['is_active' => false]);
        $staff = $this->makeUser('employee', $this->branch, true, ['reporting_manager_id' => $manager['employee']->id]);
        $this->assertSame(['manager'], $this->steps(OvertimeRequest::class, $this->overtime($staff)));
    }

    public function test_salary_advance_follows_the_flow_and_becomes_a_loan_on_final_approval(): void
    {
        $this->flow('salary_advance', ['hr', 'branch_admin']);
        $staff = $this->makeUser('employee', $this->branch);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];

        $id = $this->actingAs($staff['user'], 'sanctum')->postJson('/api/salary-advances', ['amount' => 6000, 'recover_months' => 3])
            ->assertCreated()->json('data.id');
        $this->assertSame(['hr', 'branch_admin'], $this->steps(SalaryAdvanceRequest::class, $id));
        $counts = app(\App\Services\ApprovalWorkflowService::class)->pendingCountsByBranch([$this->branch->id]);
        $this->assertSame([$this->branch->id => 1], $counts['salary_advance']);
        $this->assertSame([], $counts['incentive']);

        $this->actingAs($hr, 'sanctum')->getJson('/api/approvals')->assertOk()->assertJsonCount(1, 'data.salary_advance');
        $this->actingAs($hr, 'sanctum')->postJson("/api/salary-advances/{$id}/approve")->assertOk();
        $this->assertSame('pending', SalaryAdvanceRequest::find($id)->status);
        $this->assertSame(0, EmployeeLoan::count());

        $this->actingAs($head, 'sanctum')->postJson("/api/salary-advances/{$id}/approve", ['amount' => 4500])->assertOk();
        $advance = SalaryAdvanceRequest::find($id);
        $this->assertSame('approved', $advance->status);
        $this->assertSame($head->id, $advance->decided_by);
        $this->assertEquals(4500, (float) EmployeeLoan::findOrFail($advance->employee_loan_id)->principal);
    }

    public function test_first_deduction_month_chosen_by_hr_survives_final_approval(): void
    {
        $this->flow('salary_advance', ['hr', 'branch_admin']);
        $staff = $this->makeUser('employee', $this->branch);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $year = now()->year + 1; // never the current month, so the old default can't pass by accident

        $id = $this->actingAs($staff['user'], 'sanctum')->postJson('/api/salary-advances', ['amount' => 3000, 'recover_months' => 3])->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/salary-advances/{$id}/approve", ['start_month' => 2, 'start_year' => $year])->assertOk();
        // The final approver sends only a note, as the Approvals inbox does.
        $this->actingAs($head, 'sanctum')->postJson("/api/salary-advances/{$id}/approve", ['note' => 'ok'])
            ->assertOk()->assertJsonFragment(['message' => "Approved. ₹3,000 will be recovered in 3 monthly instalment(s) of ₹1,000 from Feb {$year}."]);

        $loan = EmployeeLoan::findOrFail(SalaryAdvanceRequest::find($id)->employee_loan_id);
        $this->assertSame([2, $year], [(int) $loan->start_month, (int) $loan->start_year]);

        // With no month chosen, recovery still starts this month.
        $id2 = $this->actingAs($staff['user'], 'sanctum')->postJson('/api/salary-advances', ['amount' => 3000, 'recover_months' => 3])->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/salary-advances/{$id2}/approve")->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/salary-advances/{$id2}/approve")->assertOk();
        $loan2 = EmployeeLoan::findOrFail(SalaryAdvanceRequest::find($id2)->employee_loan_id);
        $this->assertSame([now()->month, now()->year], [(int) $loan2->start_month, (int) $loan2->start_year]);
    }

    public function test_advances_above_the_owner_limit_also_need_the_owner(): void
    {
        $staff = $this->makeUser('employee', $this->branch);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];

        // Only a Branch Head / the Owner sets the limit; HR can't.
        $this->actingAs($hr, 'sanctum')->putJson("/api/approval-flows/{$this->branch->id}/salary_advance",
            ['steps' => [['approver_type' => 'hr']], 'owner_above_amount' => 10000])->assertForbidden();
        $this->actingAs($head, 'sanctum')->putJson("/api/approval-flows/{$this->branch->id}/salary_advance",
            ['steps' => [['approver_type' => 'hr']], 'owner_above_amount' => 10000])->assertOk();
        $this->actingAs($head, 'sanctum')->getJson("/api/approval-flows?branch_id={$this->branch->id}")->assertOk()
            ->assertJsonPath('data.3.module', 'salary_advance')->assertJsonPath('data.3.owner_above_amount', 10000);

        $big = $this->actingAs($staff['user'], 'sanctum')->postJson('/api/salary-advances', ['amount' => 15000, 'recover_months' => 3])->json('data.id');
        $this->assertSame(['hr', 'tenant_admin'], $this->steps(SalaryAdvanceRequest::class, $big));
        $this->actingAs($hr, 'sanctum')->postJson("/api/salary-advances/{$big}/approve")->assertOk();
        $this->assertSame('pending', SalaryAdvanceRequest::find($big)->status);
        $this->actingAs($owner, 'sanctum')->postJson("/api/salary-advances/{$big}/approve")->assertOk();
        $this->assertSame('approved', SalaryAdvanceRequest::find($big)->status);

        // A small advance stays with HR -- unless HR raises it above the limit.
        $small = $this->actingAs($staff['user'], 'sanctum')->postJson('/api/salary-advances', ['amount' => 5000, 'recover_months' => 1])->json('data.id');
        $this->assertSame(['hr'], $this->steps(SalaryAdvanceRequest::class, $small));
        $this->actingAs($hr, 'sanctum')->postJson("/api/salary-advances/{$small}/approve", ['amount' => 12000])->assertOk();
        $this->assertSame('pending', SalaryAdvanceRequest::find($small)->status);
        $this->assertSame(['hr', 'tenant_admin'], $this->steps(SalaryAdvanceRequest::class, $small));

        // Switching it off.
        $this->actingAs($head, 'sanctum')->putJson("/api/approval-flows/{$this->branch->id}/salary_advance",
            ['steps' => [['approver_type' => 'hr']], 'owner_above_amount' => null])->assertOk();
        $this->assertNull(ApprovalFlow::where('module', 'salary_advance')->value('owner_above_amount'));
    }

    public function test_exit_settlement_above_the_owner_limit_also_needs_the_owner(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $head = $this->makeUser('branch_admin', $this->branch, false)['user'];
        $owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        $staff = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2020-01-01', 'notice_period_days' => 30])['employee'];
        $basic = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Basic Salary', 'code' => 'BASIC', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true]);
        SalaryStructure::create(['employee_id' => $staff->id, 'component_id' => $basic->id, 'amount' => 12000, 'effective_from' => '2020-01-01']);
        ApprovalFlow::updateOrCreate(['branch_id' => $this->branch->id, 'module' => 'exit'],
            ['steps_json' => [['step' => 1, 'approver_type' => 'branch_admin']], 'owner_above_amount' => 1000]);

        $id = $this->actingAs($hr, 'sanctum')->postJson("/api/employees/{$staff->id}/exit", [
            'type' => 'resignation', 'resignation_date' => '2026-10-01', 'last_working_day' => '2026-10-31',
            'notice_period_days' => 30, 'notice_action' => 'waive',
        ])->assertCreated()->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/exits/{$id}/submit")->assertOk();

        // Exits have no `amount`: the limit applies to net_settlement (here mostly gratuity).
        $this->assertGreaterThan(1000, (float) EmployeeExit::find($id)->net_settlement);
        $this->assertSame(['branch_admin', 'tenant_admin'], $this->steps(EmployeeExit::class, $id));
        $this->actingAs($head, 'sanctum')->postJson("/api/exits/{$id}/approve")->assertOk();
        $this->assertSame('pending', EmployeeExit::find($id)->status);
        $this->actingAs($owner, 'sanctum')->postJson("/api/exits/{$id}/approve")->assertOk();
        $this->assertSame('approved', EmployeeExit::find($id)->status);
    }

    public function test_rejecting_a_salary_advance_at_any_step_closes_it(): void
    {
        $this->flow('salary_advance', ['hr', 'branch_admin']);
        $staff = $this->makeUser('employee', $this->branch);
        $hr = $this->makeUser('hr', $this->branch, false)['user'];
        $this->makeUser('branch_admin', $this->branch, false);

        $id = $this->actingAs($staff['user'], 'sanctum')->postJson('/api/salary-advances', ['amount' => 6000, 'recover_months' => 3])->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/salary-advances/{$id}/reject", ['note' => 'Not this month'])->assertOk();
        $this->assertSame('rejected', SalaryAdvanceRequest::find($id)->status);
        $this->assertSame(0, EmployeeLoan::count());
    }
}
