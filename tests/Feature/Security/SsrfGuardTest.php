<?php

namespace Tests\Feature\Security;

use App\Models\BiometricConfig;
use App\Models\Branch;
use App\Models\User;
use App\Services\BiometricAttendanceService;
use App\Support\Net\PublicHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Audit #7: admin-set biometric URLs and SMTP hosts cannot reach this server or the private network. */
class SsrfGuardTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany('Ssrf Motors'));
        $this->admin = $this->makeUser('tenant_admin', $this->branch, false)['user'];
    }

    public function test_public_host_classification(): void
    {
        foreach (['127.0.0.1', '10.0.0.5', '172.16.1.1', '192.168.1.1', '169.254.169.254', '0.0.0.0', '::1', 'fe80::1', '::ffff:127.0.0.1', 'localhost'] as $host) {
            $this->assertFalse(PublicHost::allowed($host), $host);
        }
        $this->assertTrue(PublicHost::allowed('8.8.8.8'));
        $this->assertFalse(PublicHost::allowedUrl('http://8.8.8.8/api'));
        $this->assertTrue(PublicHost::allowedUrl('https://8.8.8.8/api'));
    }

    public function test_biometric_url_must_be_public_https(): void
    {
        $base = ['ins_code' => 'INS1', 'api_token' => 'secret', 'enabled' => true];
        foreach (['http://bio.example/api', 'https://127.0.0.1/api', 'https://169.254.169.254/latest/meta-data', 'https://10.0.0.1/api'] as $url) {
            $this->actingAs($this->admin, 'sanctum')->putJson("/api/branches/{$this->branch->id}/biometric-config", $base + ['api_url' => $url])
                ->assertStatus(422)->assertJsonValidationErrors('api_url');
            $this->actingAs($this->admin, 'sanctum')->postJson("/api/branches/{$this->branch->id}/biometric-config/test", $base + ['api_url' => $url])
                ->assertStatus(422);
        }
    }

    public function test_a_private_url_saved_earlier_is_refused_at_fetch_time(): void
    {
        Http::fake();
        $this->expectException(\RuntimeException::class);

        app(BiometricAttendanceService::class)->fetch('https://127.0.0.1/api', 't', 'INS1', '2026-01-01', '2026-01-01');
    }

    public function test_a_failed_fetch_does_not_echo_the_raw_error(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect to internal-db port 5432'));

        try {
            app(BiometricAttendanceService::class)->fetch('https://8.8.8.8/api', 't', 'INS1', '2026-01-01', '2026-01-01');
            $this->fail('expected a failure');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('internal-db', $e->getMessage());
        }
    }

    public function test_smtp_host_must_be_public(): void
    {
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/notification-settings', ['email_enabled' => true, 'smtp_enabled' => true, 'smtp_credentials' => [
            'host' => '127.0.0.1', 'port' => 25, 'encryption' => 'none', 'from_address' => 'hr@ssrf.test',
        ]])->assertStatus(422)->assertJsonValidationErrors('smtp_credentials.host');
    }
}
