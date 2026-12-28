<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** App\Http\Middleware\SecurityHeaders, registered globally in bootstrap/app.php. */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_json_responses_carry_the_hardening_headers(): void
    {
        $this->postJson('/api/auth/login', [])->assertStatus(422)
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(self), geolocation=(self), microphone=()')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_is_sent_only_over_https(): void
    {
        $this->postJson('https://localhost/api/auth/login', [])
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
