<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\EnforceIdleTimeout;
use App\Mail\NewDeviceLoginMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Auth\DeviceLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Signed-in devices, idle timeout, the security audit trail and new-device alerts. */
class SessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private Company $company;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany();
        $this->branch = $this->makeBranch($this->company);
    }

    private function login(User $user, string $agent = self::CHROME_WINDOWS, string $password = 'password')
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => $password], ['User-Agent' => $agent]);
    }

    private function as(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function securityRows(string $event)
    {
        return DB::table('activity_log')->where('log_name', 'security')->where('event', $event)->orderBy('id')->get()
            ->map(fn ($row) => (object) ['row' => $row, 'props' => json_decode($row->properties, true)]);
    }

    public function test_device_label_summarises_browser_and_os(): void
    {
        $this->assertSame('Chrome on Windows', DeviceLabel::from(self::CHROME_WINDOWS));
        $this->assertSame('Safari on iOS', DeviceLabel::from(self::SAFARI_IPHONE));
        $this->assertSame('Unknown device', DeviceLabel::from(null));
    }

    public function test_login_records_device_and_sessions_can_be_listed_and_revoked(): void
    {
        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $token = $this->login($user)->assertOk()->json('data.token');
        $other = $user->createToken('Old laptop')->accessToken;

        $current = PersonalAccessToken::findToken($token);
        $this->assertSame('Chrome on Windows', $current->name);
        $this->assertSame('127.0.0.1', $current->ip_address);
        $this->assertStringContainsString('Chrome/120', $current->user_agent);

        $list = $this->as($token)->getJson('/api/auth/sessions')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $byId = collect($list)->keyBy('id');
        $this->assertTrue($byId[$current->id]['is_current']);
        $this->assertFalse($byId[$other->id]['is_current']);
        $this->assertSame('Old laptop', $byId[$other->id]['device']);

        $this->as($token)->deleteJson("/api/auth/sessions/{$other->id}")->assertOk();
        $this->assertNull(PersonalAccessToken::find($other->id));
        $this->assertCount(1, $this->securityRows('session_revoked'));

        // Someone else's session is not yours to end.
        ['user' => $stranger] = $this->makeUser('employee', $this->branch);
        $theirs = $stranger->createToken('Phone')->accessToken;
        $this->as($token)->deleteJson("/api/auth/sessions/{$theirs->id}")->assertNotFound();
        $this->assertNotNull(PersonalAccessToken::find($theirs->id));
    }

    public function test_sign_out_other_devices_keeps_this_one(): void
    {
        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $token = $this->login($user)->json('data.token');
        $user->createToken('Shop PC 1');
        $user->createToken('Shop PC 2');

        $this->as($token)->deleteJson('/api/auth/sessions/others')->assertOk()->assertJsonPath('data.revoked', 2);

        $this->assertSame(1, $user->tokens()->count());
        $this->as($token)->getJson('/api/auth/me')->assertOk();
        $this->assertSame(2, $this->securityRows('sessions_revoked_others')->first()->props['count']);
    }

    public function test_idle_web_session_expires_after_the_limit(): void
    {
        config(['security.session.idle_minutes' => 30]);
        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $new = $user->createToken('Chrome on Windows');

        $new->accessToken->forceFill(['last_used_at' => now()->subMinutes(10)])->save();
        $this->as($new->plainTextToken)->getJson('/api/auth/me')->assertOk();

        $new->accessToken->forceFill(['last_used_at' => now()->subMinutes(31)])->save();
        $this->as($new->plainTextToken)->getJson('/api/auth/me')
            ->assertStatus(401)->assertJsonPath('code', 'SESSION_IDLE_EXPIRED');

        $this->assertNull(PersonalAccessToken::find($new->accessToken->id), 'the idle token is deleted');
        $this->assertCount(1, $this->securityRows('session_idle_expired'));
    }

    public function test_mobile_session_uses_the_longer_idle_window(): void
    {
        config(['security.session.idle_minutes' => 30, 'security.session.mobile_idle_days' => 30]);
        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $new = $user->createToken('Pixel 7', ['*', EnforceIdleTimeout::MOBILE_ABILITY]);

        $new->accessToken->forceFill(['last_used_at' => now()->subHours(5)])->save();
        $this->as($new->plainTextToken)->getJson('/api/auth/me')->assertOk();

        $new->accessToken->forceFill(['last_used_at' => now()->subDays(31)])->save();
        $this->as($new->plainTextToken)->getJson('/api/auth/me')->assertStatus(401)->assertJsonPath('code', 'SESSION_IDLE_EXPIRED');
    }

    public function test_mobile_login_names_and_flags_the_token(): void
    {
        $this->company->forceFill(['settings' => array_merge($this->company->settings ?? [], ['mobile_app' => 'on'])])->save();
        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $this->app['auth']->forgetGuards();

        $token = $this->postJson('/api/auth/login',
            ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel 7'],
            ['X-Client' => 'mobile-android', 'X-App-Version' => '99.0.0'])->assertOk()->json('data.token');

        $model = PersonalAccessToken::findToken($token);
        $this->assertSame('Pixel 7', $model->name);
        $this->assertTrue(EnforceIdleTimeout::isMobileToken($model));
    }

    public function test_failed_login_is_audited_without_the_password(): void
    {
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        $this->login($user, self::CHROME_WINDOWS, 'Wr0ng-Secret-99')->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'nobody@test.com', 'password' => 'Wr0ng-Secret-99'])->assertStatus(422);

        $rows = $this->securityRows('login_failed');
        $this->assertCount(2, $rows);
        $wrong = $rows->first(fn ($r) => $r->props['email'] === strtolower($user->email));
        $this->assertSame('wrong_password', $wrong->props['reason']);
        $this->assertSame('127.0.0.1', $wrong->props['ip']);
        $this->assertSame($user->id, (int) $wrong->row->subject_id);
        $this->assertSame('unknown_email', $rows->first(fn ($r) => $r->props['email'] === 'nobody@test.com')->props['reason']);
        foreach ($rows as $r) {
            $this->assertStringNotContainsString('Wr0ng-Secret-99', $r->row->properties);
        }
    }

    public function test_login_logout_and_password_change_are_audited(): void
    {
        ['user' => $user] = $this->makeUser('employee', $this->branch);
        $token = $this->login($user)->json('data.token');

        $this->as($token)->postJson('/api/auth/change-password', [
            'current_password' => 'password', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
        ])->assertOk();
        $this->as($token)->postJson('/api/auth/logout')->assertOk();

        $this->assertSame('Chrome on Windows', $this->securityRows('login')->first()->props['device']);
        $this->assertCount(1, $this->securityRows('password_changed'));
        $this->assertCount(1, $this->securityRows('logout'));
    }

    public function test_pii_view_is_logged_once_per_viewer_employee_and_hour(): void
    {
        ['user' => $admin] = $this->makeUser('tenant_admin', $this->branch);
        ['employee' => $employee] = $this->makeUser('employee', $this->branch, true, ['tax_id' => 'ABCDE1234F']);

        $this->actingAs($admin, 'sanctum')->getJson("/api/employees/{$employee->id}")->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson("/api/employees/{$employee->id}")->assertOk();
        $this->assertCount(1, $this->securityRows('pii_viewed'));

        // Looking at your own record is not logged.
        $this->actingAs($admin, 'sanctum')->getJson("/api/employees/{$admin->employee_id}")->assertOk();
        $this->assertCount(1, $this->securityRows('pii_viewed'));

        $this->travel(61)->minutes();
        $this->actingAs($admin, 'sanctum')->getJson("/api/employees/{$employee->id}")->assertOk();
        $this->assertCount(2, $this->securityRows('pii_viewed'));
        $this->assertSame($employee->id, (int) $this->securityRows('pii_viewed')->last()->row->subject_id);
    }

    public function test_first_ever_login_sends_the_new_sign_in_alert(): void
    {
        Mail::fake();
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        $this->login($user, self::CHROME_WINDOWS)->assertOk();

        Mail::assertSent(NewDeviceLoginMail::class, 1);
        Mail::assertSent(NewDeviceLoginMail::class, fn ($mail) => $mail->hasTo($user->email) && $mail->firstSignIn
            && $mail->envelope()->subject === 'New sign-in to your PeopleNex account');
        $rows = $this->securityRows('new_device_login');
        $this->assertCount(1, $rows);
        $this->assertTrue($rows->first()->props['first_sign_in']);
    }

    public function test_a_second_login_from_the_same_device_sends_nothing(): void
    {
        Mail::fake();
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        $this->login($user, self::CHROME_WINDOWS)->assertOk();   // first ever: alerted
        $this->login($user, self::CHROME_WINDOWS)->assertOk();   // same device + IP: quiet

        Mail::assertSent(NewDeviceLoginMail::class, 1);
    }

    public function test_new_device_alert_is_sent_once_per_new_device(): void
    {
        Mail::fake();
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        $this->login($user, self::CHROME_WINDOWS)->assertOk();   // first ever
        $this->login($user, self::SAFARI_IPHONE)->assertOk();    // new device
        $this->login($user, self::SAFARI_IPHONE)->assertOk();    // seen now
        $this->login($user, self::CHROME_WINDOWS)->assertOk();   // seen before

        Mail::assertSent(NewDeviceLoginMail::class, 2);
        Mail::assertSent(NewDeviceLoginMail::class, fn ($mail) => $mail->device === 'Safari on iOS' && ! $mail->firstSignIn);
        $this->assertCount(2, $this->securityRows('new_device_login'));
    }

    public function test_a_throttled_login_is_logged_once_and_still_answers_429(): void
    {
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        for ($i = 0; $i < 5; $i++) {
            $this->login($user, self::CHROME_WINDOWS, 'wrong-' . $i)->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['email' => strtoupper($user->email), 'password' => 'wrong'])
            ->assertStatus(429)->assertJsonPath('message', 'Too Many Attempts.')->assertHeader('Retry-After');

        $rows = $this->securityRows('login_throttled');
        $this->assertCount(1, $rows);
        $this->assertSame(strtolower($user->email), $rows->first()->props['email']);
        $this->assertSame('per_email_ip', $rows->first()->props['limit']);
        $this->assertSame('127.0.0.1', $rows->first()->props['ip']);
    }

    public function test_repeated_throttled_logins_within_a_minute_log_only_once(): void
    {
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        for ($i = 0; $i < 5; $i++) {
            $this->login($user, self::CHROME_WINDOWS, 'wrong-' . $i)->assertStatus(422);
        }
        for ($i = 0; $i < 4; $i++) {
            $this->login($user, self::CHROME_WINDOWS, 'wrong')->assertStatus(429);
        }

        $this->assertCount(1, $this->securityRows('login_throttled'));
    }

    public function test_marking_an_employee_terminated_on_the_profile_blocks_their_login(): void
    {
        ['user' => $admin] = $this->makeUser('tenant_admin', $this->branch);
        ['user' => $user, 'employee' => $employee] = $this->makeUser('employee', $this->branch);
        $user->createToken('Phone');

        $this->actingAs($admin, 'sanctum')->putJson("/api/employees/{$employee->id}", ['status' => 'terminated'])->assertOk();

        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_session_payload_includes_the_idle_minutes(): void
    {
        config(['security.session.idle_minutes' => 45]);
        ['user' => $user] = $this->makeUser('employee', $this->branch);

        $this->login($user)->assertOk()->assertJsonPath('data.user.session_idle_minutes', 45);
        $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.session_idle_minutes', 45);
    }
}
