<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\User;
use App\Support\Auth\Totp;
use App\Support\Auth\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        // The base TestCase turns these off for legacy tests.
        config(['security.two_factor.enforce' => true, 'security.step_up.enforce' => true]);

        $this->branch = $this->makeBranch($this->makeCompany());
    }

    private function enrol(User $user): string
    {
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        return $secret;
    }

    private function currentCode(string $secret): string
    {
        return Totp::at($secret, Totp::stepFor(time()));
    }

    private function login(User $user): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password']);
    }

    public function test_login_with_2fa_returns_challenge_then_token_for_a_valid_code(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $secret = $this->enrol($owner);

        $login = $this->login($owner)->assertOk()
            ->assertJson(['two_factor' => true, 'expires_in' => 300])
            ->assertJsonMissingPath('data.token');
        $challenge = $login->json('challenge_token');
        $this->assertNotEmpty($challenge);
        $this->assertSame(0, $owner->tokens()->count());

        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->currentCode($secret)])
            ->assertOk()
            ->assertJsonStructure(['data' => ['user', 'token', 'branches']])
            ->assertJsonPath('data.user.two_factor_enabled', true);

        // Single use.
        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->currentCode($secret)])
            ->assertStatus(410)->assertJsonPath('code', 'CHALLENGE_EXPIRED');

        $this->assertDatabaseHas('activity_log', ['event' => 'two_factor_login', 'subject_id' => $owner->id]);
    }

    public function test_wrong_code_is_422_and_audited(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $this->enrol($owner);
        $challenge = $this->login($owner)->json('challenge_token');

        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertDatabaseHas('activity_log', ['event' => 'two_factor_failed', 'subject_id' => $owner->id]);
    }

    public function test_a_used_code_cannot_be_replayed(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $secret = $this->enrol($owner);
        $code = $this->currentCode($secret);

        $first = $this->login($owner)->json('challenge_token');
        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $first, 'code' => $code])->assertOk();

        $second = $this->login($owner)->json('challenge_token');
        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $second, 'code' => $code])
            ->assertStatus(422);
    }

    public function test_recovery_code_works_once(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $this->enrol($owner);
        $codes = TwoFactor::regenerateRecoveryCodes($owner->fresh());

        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $this->assertSame(10, strlen($code));
        }

        $first = $this->login($owner)->json('challenge_token');
        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $first, 'recovery_code' => $codes[0]])
            ->assertOk()->assertJsonStructure(['data' => ['token']]);

        $second = $this->login($owner)->json('challenge_token');
        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $second, 'recovery_code' => $codes[0]])
            ->assertStatus(422)->assertJsonValidationErrors('recovery_code');

        $this->assertCount(7, $owner->fresh()->two_factor_recovery_codes);
    }

    public function test_expired_challenge_is_410(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $secret = $this->enrol($owner);
        $challenge = $this->login($owner)->json('challenge_token');

        $this->travel(301)->seconds();

        $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->currentCode($secret)])
            ->assertStatus(410)->assertJsonPath('code', 'CHALLENGE_EXPIRED');
    }

    public function test_unenrolled_owner_is_blocked_until_setup_and_can_enrol(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        Sanctum::actingAs($owner);

        $this->getJson('/api/employees')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED');
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.user.two_factor_required', true)
            ->assertJsonPath('data.user.two_factor_enabled', false);

        $setup = $this->postJson('/api/auth/two-factor/setup')->assertOk()->assertJsonStructure(['secret', 'otpauth_url']);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $setup->json('secret'));
        $this->assertStringStartsWith('otpauth://totp/', $setup->json('otpauth_url'));
        $this->assertStringContainsString('issuer=PeopleNex', $setup->json('otpauth_url'));

        $confirm = $this->postJson('/api/auth/two-factor/confirm', ['code' => $this->currentCode($setup->json('secret'))])
            ->assertOk()->assertJsonCount(8, 'recovery_codes');
        $this->assertSame(10, strlen($confirm->json('recovery_codes.0')));

        // Only ciphertext is stored, never the codes or the secret in clear.
        $raw = DB::table('users')->where('id', $owner->id)->first();
        $this->assertStringNotContainsString($confirm->json('recovery_codes.0'), (string) $raw->two_factor_recovery_codes);
        $this->assertStringNotContainsString($setup->json('secret'), (string) $raw->two_factor_secret);

        Sanctum::actingAs($owner->fresh());
        $this->getJson('/api/employees')->assertOk();
    }

    public function test_owner_cannot_disable_required_2fa(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $secret = $this->enrol($owner);
        Sanctum::actingAs($owner->fresh());

        $this->deleteJson('/api/auth/two-factor', ['password' => 'password', 'code' => $this->currentCode($secret)])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED_FOR_ROLE');
    }

    public function test_wrong_password_on_recovery_codes_is_422_not_401(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $this->enrol($owner);
        Sanctum::actingAs($owner->fresh());

        $this->postJson('/api/auth/two-factor/recovery-codes', ['password' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/auth/two-factor/recovery-codes', ['password' => 'password'])
            ->assertOk()->assertJsonCount(8, 'recovery_codes');
    }

    public function test_plain_employee_is_not_affected(): void
    {
        $employee = $this->makeUser('employee', $this->branch)['user'];

        $this->login($employee)->assertOk()->assertJsonStructure(['data' => ['token']]);

        Sanctum::actingAs($employee);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.two_factor_required', false);
        $this->getJson('/api/employees')->assertOk();
    }

    public function test_enforcement_switch_off_lets_unenrolled_owner_through(): void
    {
        config(['security.two_factor.enforce' => false]);
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        Sanctum::actingAs($owner);

        $this->getJson('/api/employees')->assertOk();
    }

    public function test_two_factor_is_opt_in_by_default_and_owner_can_turn_it_off(): void
    {
        config(['security.two_factor.enforce' => (require config_path('security.php'))['two_factor']['enforce']]);
        $this->assertFalse(TwoFactor::enforced());

        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        Sanctum::actingAs($owner);
        $this->getJson('/api/employees')->assertOk();
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.two_factor_required', false);

        $secret = $this->enrol($owner);
        Sanctum::actingAs($owner->fresh());
        $this->deleteJson('/api/auth/two-factor', ['password' => 'password', 'code' => $this->currentCode($secret)])->assertOk();
        $this->assertFalse($owner->fresh()->hasTwoFactorEnabled());
    }

    public function test_step_up_required_then_allowed_after_confirm(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $secret = $this->enrol($owner);
        $challenge = $this->login($owner)->json('challenge_token');
        $token = $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->currentCode($secret)])
            ->json('data.token');

        $role = ['name' => 'Auditor', 'permissions' => ['employees.view'], 'data_scope' => 'branch'];

        $this->withToken($token)->postJson('/api/roles', $role)
            ->assertStatus(403)->assertJsonPath('code', 'STEP_UP_REQUIRED');

        $this->withToken($token)->postJson('/api/auth/confirm', ['password' => 'wrong-password'])->assertStatus(422);

        $this->withToken($token)->postJson('/api/auth/confirm', ['password' => 'password'])
            ->assertOk()->assertJsonStructure(['confirmed_until']);

        $response = $this->withToken($token)->postJson('/api/roles', $role);
        $this->assertNotSame('STEP_UP_REQUIRED', $response->json('code'));
        $this->assertNotSame(403, $response->status());
    }

    public function test_step_up_expires_after_fifteen_minutes(): void
    {
        $owner = $this->makeUser('tenant_admin', $this->branch)['user'];
        $this->enrol($owner);
        Sanctum::actingAs($owner->fresh());
        $role = ['name' => 'Auditor', 'permissions' => ['employees.view'], 'data_scope' => 'branch'];

        $this->postJson('/api/auth/confirm', ['password' => 'password'])->assertOk();
        $this->travel(16)->minutes();

        $this->postJson('/api/roles', $role)->assertStatus(403)->assertJsonPath('code', 'STEP_UP_REQUIRED');
    }
}
