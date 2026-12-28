<?php

namespace Tests\Feature;

use App\Mail\NotificationMail;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Login details, admin resets and "forgot password": sent through the outbox, retried, and leaving no secret behind. */
class AccountEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://app.example.test']);
        $branch = $this->makeBranch($this->makeCompany(), 'Main');
        $this->admin = $this->makeUser('tenant_admin', $branch, false)['user'];
        $this->employee = $this->makeUser('employee', $branch)['user'];
    }

    private function resetByAdmin(): string
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->admin, 'sanctum')->postJson("/api/users/{$this->employee->id}/reset-password")
            ->assertOk()->json('credentials.password');
    }

    public function test_forgot_password_emails_a_working_link_to_the_web_app(): void
    {
        Mail::fake();
        $this->postJson('/api/auth/forgot-password', ['email' => $this->employee->email])->assertOk();

        $sent = Mail::sent(NotificationMail::class, fn ($m) => $m->hasTo($this->employee->email));
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith('/reset-password?token=', $sent[0]->link);
        $this->assertStringContainsString('https://app.example.test/reset-password?token=', $sent[0]->render());

        parse_str(parse_url($sent[0]->link, PHP_URL_QUERY), $query);
        $this->postJson('/api/auth/reset-password', $query + ['password' => 'Fresh2026', 'password_confirmation' => 'Fresh2026'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => $this->employee->email, 'password' => 'Fresh2026'])->assertOk();
    }

    public function test_forgot_password_answers_the_same_for_an_unknown_email_and_a_platform_admin_gets_theirs(): void
    {
        Mail::fake();
        $known = $this->postJson('/api/auth/forgot-password', ['email' => $this->employee->email])->assertOk()->json();
        $this->assertSame($known, $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk()->json());

        $platform = User::factory()->create(['branch_id' => null, 'is_super_admin' => true]);
        $this->postJson('/api/auth/forgot-password', ['email' => $platform->email])->assertOk();
        Mail::assertSent(NotificationMail::class, fn ($m) => $m->hasTo($platform->email));
    }

    public function test_adding_a_user_emails_their_login_details_with_a_correct_sign_in_link(): void
    {
        Mail::fake();
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/users', [
            'name' => 'New Admin', 'email' => 'new.admin@example.test', 'password' => 'Start2026',
            'role' => 'tenant_admin', 'user_type' => 'system',
        ])->assertCreated();

        Mail::assertSent(NotificationMail::class, function ($m) {
            return $m->hasTo('new.admin@example.test')
                && in_array('Temporary password: Start2026', $m->lines, true)
                && str_contains($m->render(), 'href="https://app.example.test/login"');
        });
    }

    public function test_a_failed_email_is_retried_and_the_password_is_never_readable_in_the_outbox(): void
    {
        // Nothing listens on port 1, so the first send fails.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $password = $this->resetByAdmin();

        $log = NotificationLog::where('event', 'account.password_reset')->sole();
        $this->assertSame(['queued', 1], [$log->status, $log->attempts]);
        $this->assertStringNotContainsString($password, json_encode($log->getAttributes()));

        Mail::fake();
        $this->travel(3)->minutes();
        $this->artisan('notifications:dispatch')->assertSuccessful();

        Mail::assertSent(NotificationMail::class, fn ($m) => in_array("Temporary password: {$password}", $m->lines, true));
        $this->assertSame('sent', $log->fresh()->status);
        $this->assertNull($log->fresh()->variables, 'the secret is wiped once sent');
    }

    public function test_a_newer_reset_replaces_an_email_still_waiting(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $old = $this->resetByAdmin();
        $new = $this->resetByAdmin();

        Mail::fake();
        $this->travel(3)->minutes();
        $this->artisan('notifications:dispatch')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(NotificationMail::class, fn ($m) => in_array("Temporary password: {$new}", $m->lines, true)
            && ! in_array("Temporary password: {$old}", $m->lines, true));
    }
}
