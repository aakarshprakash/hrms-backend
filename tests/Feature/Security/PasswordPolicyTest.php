<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #6: temporary passwords are enforced by the server; initial passwords are strong. */
class PasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_who_must_change_their_password_can_do_nothing_else(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $user] = $this->makeUser('employee', $branch);
        $user->forceFill(['must_change_password' => true])->save();

        $this->actingAs($user, 'sanctum')->getJson('/api/me/kiosk-pin')
            ->assertForbidden()->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
        $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->assertOk();

        $this->actingAs($user, 'sanctum')->postJson('/api/auth/change-password', [
            'current_password' => 'password', 'password' => 'NewPass2026', 'password_confirmation' => 'NewPass2026',
        ])->assertOk();

        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/me/kiosk-pin')->assertOk();
    }

    private function newHire(array $extra): array
    {
        return array_merge([
            'branch_id' => $this->branch->id, 'employee_code' => 'NH-' . random_int(100, 999), 'first_name' => 'New', 'last_name' => 'Hire',
            'email' => 'hire' . random_int(1000, 9999) . '@test.com', 'date_of_joining' => '2026-01-01', 'date_of_birth' => '1995-04-01',
            'employment_type' => 'full_time', 'create_login' => true, 'send_welcome_email' => false,
        ], $extra);
    }

    private $branch;

    public function test_initial_passwords_cannot_come_from_the_date_of_birth_or_be_weak(): void
    {
        $this->branch = $this->makeBranch($this->makeCompany());
        ['user' => $admin] = $this->makeUser('tenant_admin', $this->branch, false);
        $this->actingAs($admin, 'sanctum');

        $this->postJson('/api/employees', $this->newHire(['password_option' => 'dob']))->assertStatus(422)->assertJsonValidationErrors('password_option');
        $this->postJson('/api/employees', $this->newHire(['password_option' => 'manual', 'password' => 'abc123']))->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/employees', $this->newHire(['password_option' => 'manual', 'password' => 'onlyletters']))->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/employees', $this->newHire(['password_option' => 'manual', 'password' => 'Chosen2026']))->assertCreated();
        $auto = $this->postJson('/api/employees', $this->newHire(['password_option' => 'auto']))->assertCreated();
        $this->assertNotSame('01041995', $auto->json('credentials.password'));
    }
}
