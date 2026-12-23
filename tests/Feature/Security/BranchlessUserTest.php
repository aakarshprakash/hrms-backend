<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** BA #9 / User.php accessibleBranchIds(): a branch-level user with no branch sees nothing, not everything. */
class BranchlessUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_scoped_user_without_a_branch_sees_no_branches_or_employees(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Branch 1');
        $this->makeBranch($company, 'Branch 2');
        $this->makeUser('employee', $branch);

        $hr = $this->makeUser('hr', $branch, false)['user'];
        $hr->update(['branch_id' => null]);
        $hr = $hr->fresh();

        $this->assertSame([], $hr->accessibleBranchIds());
        $this->assertFalse($hr->canAccessBranch($branch->id));

        $this->actingAs($hr, 'sanctum')->getJson('/api/branches')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($hr, 'sanctum')->getJson('/api/employees')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_company_wide_owner_without_a_branch_still_sees_every_branch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Branch 1');
        $this->makeBranch($company, 'Branch 2');

        $owner = $this->makeUser('tenant_admin', $branch, false)['user'];
        $owner->update(['branch_id' => null]);

        $this->assertNull($owner->fresh()->accessibleBranchIds());
        $this->actingAs($owner->fresh(), 'sanctum')->getJson('/api/branches')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_self_service_user_without_a_branch_keeps_their_own_employee_branch(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $user] = $this->makeUser('employee', $branch);
        $user->update(['branch_id' => null]);

        $this->assertSame([$branch->id], $user->fresh()->accessibleBranchIds());
    }
}
