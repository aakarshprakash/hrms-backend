<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LeaveType;
use App\Models\SalaryComponent;
use App\Models\Scopes\BranchScope;
use App\Models\StatutoryRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** New branches inherit the company's pay setup; missing_day_policy is settable on the branch. */
class BranchDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->makeBranch($this->makeCompany('Grand Motors'), 'Chakkarakkal');
        $this->owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        $this->seedSetup($this->branch, 'GM');

        // Another company in the group: never copied across.
        $this->seedSetup($this->makeBranch($this->makeCompany('Legacy Motors'), 'Kannur'), 'LM');
    }

    private function seedSetup(Branch $branch, string $prefix): void
    {
        SalaryComponent::create(['branch_id' => $branch->id, 'name' => "{$prefix} Basic", 'code' => "{$prefix}BASIC", 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true]);
        StatutoryRule::create(['branch_id' => $branch->id, 'rule_type' => 'PF', 'config_json' => ['tag' => $prefix], 'is_active' => true, 'country' => 'IN']);
        LeaveType::create(['branch_id' => $branch->id, 'name' => "{$prefix} Casual", 'days_per_year' => 12, 'paid' => true]);
    }

    private function names(string $model, int $branchId, string $column = 'name'): array
    {
        return $model::withoutGlobalScopes()->where('branch_id', $branchId)->pluck($column)->all();
    }

    public function test_a_new_branch_copies_pay_components_statutory_rules_and_leave_types_from_its_own_company(): void
    {
        $id = $this->actingAs($this->owner, 'sanctum')->postJson('/api/branches', ['name' => 'Thalassery'])
            ->assertCreated()->json('data.id');

        $this->assertSame(['GM Basic'], $this->names(SalaryComponent::class, $id));
        $this->assertSame(['GM Casual'], $this->names(LeaveType::class, $id));
        $rules = StatutoryRule::withoutGlobalScopes()->where('branch_id', $id)->get();
        $this->assertCount(1, $rules);
        $this->assertSame(['tag' => 'GM'], $rules->first()->config_json);
        $this->assertSame($this->branch->company_id, SalaryComponent::withoutGlobalScopes()->where('branch_id', $id)->value('company_id'));

        // The source branch is untouched.
        $this->assertSame(['GM Basic'], $this->names(SalaryComponent::class, $this->branch->id));
    }

    public function test_copy_defaults_false_starts_the_branch_empty(): void
    {
        $id = $this->actingAs($this->owner, 'sanctum')->postJson('/api/branches', ['name' => 'Empty', 'copy_defaults' => false])
            ->assertCreated()->json('data.id');

        $this->assertSame(0, SalaryComponent::withoutGlobalScope(BranchScope::class)->where('branch_id', $id)->count());
        $this->assertSame(0, LeaveType::withoutGlobalScope(BranchScope::class)->where('branch_id', $id)->count());
        $this->assertSame(0, StatutoryRule::withoutGlobalScope(BranchScope::class)->where('branch_id', $id)->count());
    }

    public function test_missing_day_policy_is_settable_and_survives_other_attendance_setting_updates(): void
    {
        $url = "/api/branches/{$this->branch->id}";
        $api = $this->actingAs($this->owner, 'sanctum');

        $api->putJson($url, ['attendance_settings' => ['missing_day_policy' => 'sometimes']])
            ->assertStatus(422)->assertJsonValidationErrors('attendance_settings.missing_day_policy');

        $api->putJson($url, ['attendance_settings' => ['missing_day_policy' => 'paid']])->assertOk()
            ->assertJsonPath('data.attendance_settings.missing_day_policy', 'paid');

        // A form that only knows late marks must not wipe the policy.
        $api->putJson($url, ['attendance_settings' => ['late_marks_per_half_day' => 3]])->assertOk()
            ->assertJsonPath('data.attendance_settings.missing_day_policy', 'paid')
            ->assertJsonPath('data.attendance_settings.late_marks_per_half_day', 3);

        $this->assertSame('paid', $this->branch->fresh()->attendanceSetting('missing_day_policy'));
    }
}
