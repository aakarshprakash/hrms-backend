<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\User;
use App\Support\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminTwoFactorResetTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->makeBranch($this->makeCompany());
    }

    private function enrol(User $user): User
    {
        $user->forceFill([
            'two_factor_secret' => Totp::generateSecret(),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => ['hash-a', 'hash-b'],
            'two_factor_last_step' => 123,
        ])->save();

        return $user->fresh();
    }

    public function test_owner_resets_hr_two_factor_and_ends_their_sessions(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $hr = $this->enrol($this->makeUser('hr', $this->branch)['user']);
        $hr->createToken('phone');
        $hr->createToken('laptop');

        Sanctum::actingAs($owner);
        $list = $this->getJson('/api/users')->assertOk()
            ->assertJsonFragment(['id' => $hr->id, 'two_factor_enabled' => true]);
        $this->assertStringNotContainsString('two_factor_secret', $list->getContent());

        $this->postJson("/api/users/{$hr->id}/two-factor/reset")->assertOk()->assertJsonStructure(['message']);

        $hr->refresh();
        $this->assertFalse($hr->hasTwoFactorEnabled());
        $this->assertNull($hr->two_factor_secret);
        $this->assertNull($hr->two_factor_recovery_codes);
        $this->assertNull($hr->two_factor_last_step);
        $this->assertSame(0, $hr->tokens()->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'security', 'event' => 'two_factor_reset_by_admin',
            'causer_id' => $owner->id, 'subject_id' => $hr->id,
        ]);
    }

    public function test_owner_signs_out_all_devices_of_a_user(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $hr = $this->enrol($this->makeUser('hr', $this->branch)['user']);
        $hr->createToken('phone');

        Sanctum::actingAs($owner);
        $this->postJson("/api/users/{$hr->id}/revoke-sessions")->assertOk();

        $this->assertSame(0, $hr->tokens()->count());
        $this->assertTrue($hr->fresh()->hasTwoFactorEnabled());
        $this->assertDatabaseHas('activity_log', [
            'event' => 'sessions_revoked_by_admin', 'causer_id' => $owner->id, 'subject_id' => $hr->id,
        ]);
    }

    public function test_hr_without_users_manage_is_forbidden(): void
    {
        $hr = $this->makeUser('hr', $this->branch)['user'];
        $employee = $this->enrol($this->makeUser('employee', $this->branch)['user']);

        Sanctum::actingAs($hr);
        $this->postJson("/api/users/{$employee->id}/two-factor/reset")->assertForbidden();
        $this->postJson("/api/users/{$employee->id}/revoke-sessions")->assertForbidden();

        $this->assertTrue($employee->fresh()->hasTwoFactorEnabled());
    }

    public function test_branch_admin_cannot_reset_the_owner(): void
    {
        $owner = $this->enrol($this->makeUser('tenant_admin', $this->branch)['user']);
        $owner->createToken('phone');
        $branchAdmin = $this->makeUser('branch_admin', $this->branch)['user'];

        Sanctum::actingAs($branchAdmin);
        $this->postJson("/api/users/{$owner->id}/two-factor/reset")->assertForbidden();
        $this->postJson("/api/users/{$owner->id}/revoke-sessions")->assertForbidden();

        $this->assertTrue($owner->fresh()->hasTwoFactorEnabled());
        $this->assertSame(1, $owner->tokens()->count());
    }

    public function test_self_reset_is_refused(): void
    {
        $owner = $this->enrol($this->makeUser('tenant_admin', $this->branch)['user']);

        Sanctum::actingAs($owner);
        $this->postJson("/api/users/{$owner->id}/two-factor/reset")->assertStatus(422);
        $this->postJson("/api/users/{$owner->id}/revoke-sessions")->assertStatus(422);

        $this->assertTrue($owner->fresh()->hasTwoFactorEnabled());
    }

    public function test_step_up_is_required(): void
    {
        // The base TestCase turns step-up off for legacy tests.
        config(['security.step_up.enforce' => true]);
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $hr = $this->enrol($this->makeUser('hr', $this->branch)['user']);

        Sanctum::actingAs($owner);
        $this->postJson("/api/users/{$hr->id}/two-factor/reset")
            ->assertStatus(403)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        $this->postJson("/api/users/{$hr->id}/revoke-sessions")
            ->assertStatus(403)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        $this->assertTrue($hr->fresh()->hasTwoFactorEnabled());

        $this->postJson('/api/auth/confirm', ['password' => 'password'])->assertOk();
        $this->postJson("/api/users/{$hr->id}/two-factor/reset")->assertOk();

        $this->assertFalse($hr->fresh()->hasTwoFactorEnabled());
    }

    public function test_platform_admin_in_support_mode_can_reset(): void
    {
        $platform = User::create([
            'name' => 'Ops', 'email' => 'ops@platform.test', 'password' => bcrypt('password'), 'is_super_admin' => true,
        ]);
        $platform->assignRole('super_admin');
        $hr = $this->enrol($this->makeUser('hr', $this->branch)['user']);

        $this->actingAs($platform, 'sanctum')->withHeader('X-Company-Id', (string) $this->branch->company_id)
            ->postJson("/api/users/{$hr->id}/two-factor/reset")->assertOk();

        $this->assertFalse($hr->fresh()->hasTwoFactorEnabled());
    }
}
