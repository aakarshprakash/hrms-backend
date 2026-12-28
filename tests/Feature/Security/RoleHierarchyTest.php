<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\Roles;
use Database\Seeders\PermissionCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Company Owner > Branch Admin > Manager > HR > Employee: labels and who may manage whom. */
class RoleHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany());
        $this->owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
    }

    private function reset(User $actor, User $target)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($actor, 'sanctum')->postJson("/api/users/{$target->id}/reset-password", ['send_email' => false]);
    }

    private function withUsersManage(string $role): User
    {
        ['user' => $user] = $this->makeUser($role, $this->branch);
        $user->givePermissionTo('users.manage');

        return $user->fresh();
    }

    /** A user whose only role is a new custom role with these permissions (branch scope). */
    private function customRoleHolder(string $label, array $permissions): User
    {
        $name = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/roles', ['name' => $label, 'permissions' => $permissions])
            ->assertCreated()->json('data.name');
        $this->app['auth']->forgetGuards();

        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $user->syncRoles([$name]);

        return $user->fresh();
    }

    public function test_the_seeder_syncs_the_hierarchy_labels(): void
    {
        Role::where('name', Roles::TENANT_ADMIN)->update(['display_name' => 'Owner']);
        Role::where('name', Roles::BRANCH_ADMIN)->update(['display_name' => 'Branch Head']);

        $this->seed(PermissionCatalogSeeder::class);

        $labels = Role::whereIn('name', array_keys(Roles::RANK))->get()->pluck('label', 'name');
        $this->assertSame('Company Owner', $labels[Roles::TENANT_ADMIN]);
        $this->assertSame('Branch Admin', $labels[Roles::BRANCH_ADMIN]);
        $this->assertSame('Manager', $labels[Roles::MANAGER]);
        $this->assertSame('HR', $labels[Roles::HR]);
        $this->assertSame('Employee', $labels[Roles::EMPLOYEE]);
    }

    public function test_role_lists_come_highest_rank_first_with_the_rank(): void
    {
        $this->actingAs($this->owner, 'sanctum');

        $options = $this->getJson('/api/roles')->assertOk()->json('options');
        $this->assertSame(['tenant_admin', 'branch_admin', 'manager', 'hr', 'employee'], array_column($options, 'name'));
        $this->assertSame([50, 40, 30, 20, 10], array_column($options, 'rank'));
        $this->assertSame('Company Owner', $options[0]['label']);

        $builtIn = collect($this->getJson('/api/roles/manage')->assertOk()->json('data'))->where('is_system', true);
        $this->assertSame(['tenant_admin', 'branch_admin', 'manager', 'hr', 'employee'], $builtIn->pluck('name')->values()->all());
    }

    public function test_a_branch_admin_cannot_manage_the_company_owner(): void
    {
        ['user' => $branchAdmin] = $this->makeUser('branch_admin', $this->branch, false);
        ['user' => $manager] = $this->makeUser('manager', $this->branch);

        $this->reset($branchAdmin, $this->owner)->assertForbidden();
        $this->reset($branchAdmin, $manager)->assertOk();
    }

    public function test_a_manager_with_user_management_can_manage_hr_but_not_a_branch_admin(): void
    {
        $manager = $this->withUsersManage('manager');
        ['user' => $hr] = $this->makeUser('hr', $this->branch);
        ['user' => $branchAdmin] = $this->makeUser('branch_admin', $this->branch);
        ['user' => $peer] = $this->makeUser('manager', $this->branch);

        $this->reset($manager, $hr)->assertOk();
        $this->reset($manager, $branchAdmin)->assertForbidden();
        $this->reset($manager, $peer)->assertForbidden();

        $assignable = array_column($this->getJson('/api/roles')->assertOk()->json('options'), 'name');
        $this->assertSame(['hr', 'employee'], $assignable);
    }

    public function test_hr_cannot_manage_a_manager_or_another_hr(): void
    {
        $hr = $this->withUsersManage('hr');
        ['user' => $manager] = $this->makeUser('manager', $this->branch);
        ['user' => $otherHr] = $this->makeUser('hr', $this->branch);
        ['user' => $employee] = $this->makeUser('employee', $this->branch);

        $this->reset($hr, $manager)->assertForbidden();
        $this->reset($hr, $otherHr)->assertForbidden();
        $this->reset($hr, $employee)->assertOk();
    }

    public function test_a_custom_role_ranks_just_below_the_lowest_built_in_role_covering_it(): void
    {
        $this->assertSame(5, Roles::customRank(Roles::SCOPE_SELF, []));
        $this->assertSame(15, Roles::customRank(Roles::SCOPE_BRANCH, ['employees.view', 'payroll.view']));
        $this->assertSame(15, Roles::customRank(Roles::SCOPE_TEAM, ['leaves.approve']));
        $this->assertSame(35, Roles::customRank(Roles::SCOPE_BRANCH, ['users.manage', 'employees.view']));
        $this->assertSame(45, Roles::customRank(Roles::SCOPE_BRANCH, ['roles.manage']));
        $this->assertSame(45, Roles::customRank(Roles::SCOPE_COMPANY, ['employees.view']));
    }

    public function test_a_custom_role_holder_keeps_the_permission_subset_guard(): void
    {
        $actor = $this->customRoleHolder('User desk', ['users.manage', 'employees.view']);
        ['user' => $manager] = $this->makeUser('manager', $this->branch);
        ['user' => $employee] = $this->makeUser('employee', $this->branch);

        // The role ranks 35, above Manager (30), but a Manager holds permissions it does not.
        $this->reset($actor, $manager)->assertForbidden();
        $this->reset($actor, $employee)->assertOk();
    }

    public function test_a_role_manager_cannot_create_a_role_at_or_above_their_own_rank(): void
    {
        // Holding roles.manage ranks this role 45: a role with roles.manage would rank 45 too.
        $actor = $this->customRoleHolder('Role desk', ['roles.manage', 'users.manage', 'employees.view']);

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/roles', ['name' => 'Clone', 'permissions' => ['roles.manage']])->assertForbidden();
        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/roles', ['name' => 'Viewer', 'permissions' => ['employees.view']])->assertCreated();
    }
}
