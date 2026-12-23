<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #8, #9: users.manage / roles.manage cannot be used to gain more access than the actor has. */
class PrivilegeEscalationTest extends TestCase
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

    /** A branch-scoped user holding a custom role with exactly these permissions. */
    private function actorWith(array $permissions): User
    {
        $name = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/roles', ['name' => 'Custom ' . count($permissions) . random_int(100, 999), 'permissions' => $permissions])
            ->assertCreated()->json('data.name');
        $this->app['auth']->forgetGuards();

        ['user' => $actor] = $this->makeUser('employee', $this->branch);
        $actor->syncRoles([$name]);

        return $actor->fresh();
    }

    public function test_a_user_manager_cannot_reset_or_edit_someone_with_more_access(): void
    {
        $actor = $this->actorWith(['users.manage', 'employees.view']);
        ['user' => $branchAdmin] = $this->makeUser('branch_admin', $this->branch, false);
        ['user' => $employee] = $this->makeUser('employee', $this->branch);

        $this->actingAs($actor, 'sanctum')->postJson("/api/users/{$branchAdmin->id}/reset-password")->assertForbidden();
        $this->actingAs($actor, 'sanctum')->putJson("/api/users/{$branchAdmin->id}", ['password' => 'Takeover2026'])->assertForbidden();
        $this->actingAs($actor, 'sanctum')->postJson("/api/users/{$employee->id}/reset-password", ['send_email' => false])->assertOk();
    }

    public function test_the_linked_employee_of_a_login_cannot_be_changed(): void
    {
        ['user' => $user, 'employee' => $own] = $this->makeUser('employee', $this->branch);
        ['employee' => $other] = $this->makeUser('employee', $this->branch);

        $this->actingAs($this->owner, 'sanctum')->putJson("/api/users/{$user->id}", ['employee_id' => $other->id])->assertStatus(422);
        $this->actingAs($this->owner, 'sanctum')->putJson("/api/users/{$user->id}", ['employee_id' => $own->id, 'name' => 'Same Link'])->assertOk();
        $this->assertSame($own->id, $user->fresh()->employee_id);
    }

    public function test_a_new_login_cannot_attach_to_an_employee_who_already_has_one(): void
    {
        ['employee' => $taken] = $this->makeUser('employee', $this->branch);

        $this->actingAs($this->owner, 'sanctum')->postJson('/api/users', [
            'name' => 'Shadow', 'email' => 'shadow@test.com', 'password' => 'Shadow2026', 'role' => 'employee',
            'user_type' => 'employee', 'branch_id' => $this->branch->id, 'employee_id' => $taken->id,
        ])->assertStatus(422);
    }

    public function test_a_role_manager_can_only_grant_permissions_they_hold(): void
    {
        $actor = $this->actorWith(['roles.manage', 'employees.view']);

        $this->actingAs($actor, 'sanctum')->postJson('/api/roles', ['name' => 'Escalated', 'permissions' => ['payroll.finalize']])->assertForbidden();
        $created = $this->actingAs($actor, 'sanctum')->postJson('/api/roles', ['name' => 'Viewer', 'permissions' => ['employees.view']])->assertCreated();

        $this->actingAs($actor, 'sanctum')->putJson('/api/roles/' . $created->json('data.id'), ['permissions' => ['employees.view', 'payroll.finalize']])->assertForbidden();
    }
}
