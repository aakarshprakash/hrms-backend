<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Notifications\FcmPush;
use App\Support\Notifications\NotificationMessage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Browsers register FCM tokens; pushes go out through FCM HTTP v1 and dead tokens are dropped. */
class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $staff;

    private ?string $keyFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany('Push Motors'));
        $this->staff = $this->makeUser('employee', $this->branch)['user'];
    }

    protected function tearDown(): void
    {
        if ($this->keyFile) {
            @unlink($this->keyFile);
        }
        parent::tearDown();
    }

    private function fcmToken(string $suffix): string
    {
        return 'fcm' . str_repeat('A', 60) . ':APA91b' . $suffix;
    }

    public function test_browsers_register_fcm_tokens_and_phones_keep_expo_tokens(): void
    {
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/me/devices', ['token' => $this->fcmToken('one'), 'platform' => 'web'])->assertCreated();
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/me/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'android'])->assertCreated();
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/me/devices', ['token' => 'short', 'platform' => 'web'])->assertStatus(422);
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/me/devices', ['token' => $this->fcmToken('two'), 'platform' => 'desktop'])->assertStatus(422);

        $this->assertSame(2, $this->tokenCount());

        $this->actingAs($this->staff, 'sanctum')->deleteJson('/api/me/devices', ['token' => $this->fcmToken('one')])->assertOk();
        $this->assertSame(1, $this->tokenCount());
    }

    private function tokenCount(): int
    {
        return app(TenantContext::class)->withoutScoping(fn () => DeviceToken::where('user_id', $this->staff->id)->count());
    }

    public function test_fcm_push_sends_title_body_and_link_and_prunes_unregistered_tokens(): void
    {
        $this->useServiceAccount();
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/me/devices', ['token' => $this->fcmToken('live'), 'platform' => 'web'])->assertCreated();
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/me/devices', ['token' => $this->fcmToken('gone'), 'platform' => 'web'])->assertCreated();

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => fn (Request $r) => str_ends_with($r['message']['token'], 'gone')
                ? Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
                : Http::response(['name' => 'projects/push-test/messages/1']),
        ]);

        $devices = app(TenantContext::class)->withoutScoping(fn () => DeviceToken::where('user_id', $this->staff->id)->get());
        app(FcmPush::class)->send($devices, new NotificationMessage('leave.decided', 'Leave approved', 'Your CL on 17 Sep is approved.', '/leaves'));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://fcm.googleapis.com/v1/projects/push-test/messages:send'
            && $r->hasHeader('Authorization', 'Bearer ya29.test')
            && $r['message']['notification'] === ['title' => 'Leave approved', 'body' => 'Your CL on 17 Sep is approved.']
            && $r['message']['data'] === ['event' => 'leave.decided', 'link' => '/leaves']);

        $left = app(TenantContext::class)->withoutScoping(fn () => DeviceToken::where('user_id', $this->staff->id)->pluck('token')->all());
        $this->assertSame([$this->fcmToken('live')], $left);
    }

    public function test_only_dead_token_errors_prune(): void
    {
        $this->assertTrue(FcmPush::tokenIsDead(404, []));
        $this->assertTrue(FcmPush::tokenIsDead(400, ['message' => 'The registration token is not a valid FCM registration token', 'details' => [['errorCode' => 'INVALID_ARGUMENT']]]));
        $this->assertFalse(FcmPush::tokenIsDead(400, ['message' => 'Invalid JSON payload', 'details' => [['errorCode' => 'INVALID_ARGUMENT']]]));
        $this->assertFalse(FcmPush::tokenIsDead(503, ['details' => [['errorCode' => 'UNAVAILABLE']]]));
    }

    /** A throwaway service-account key (generated, never stored in the repo). */
    private function useServiceAccount(): void
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = @openssl_pkey_new($options);
        if (! $key && is_readable($cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf')) {
            $key = @openssl_pkey_new($options + ['config' => $cnf]);
            $cnfOption = ['config' => $cnf];
        }
        if (! $key) {
            $this->markTestSkipped('OpenSSL cannot generate an RSA key here (no openssl.cnf).');
        }
        openssl_pkey_export($key, $pem, null, $cnfOption ?? []);

        $this->keyFile = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->keyFile, json_encode([
            'type' => 'service_account', 'project_id' => 'push-test', 'private_key' => $pem,
            'client_email' => 'push@push-test.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config(['services.fcm.credentials' => $this->keyFile, 'services.fcm.project_id' => null]);
    }
}
