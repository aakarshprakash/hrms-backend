<?php

namespace App\Services\Users;

use App\Models\Company;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Notifications\Gateways\MailGateway;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/**
 * Sign-in emails: login details, a password reset by an admin, and the "forgot password" link. They go
 * through the notification outbox, so the request doesn't wait for the mail server and a failed send is
 * retried. Passwords and links are encrypted in the outbox and wiped once the email is sent or given up on.
 */
class AccountMailer
{
    /** Outbox events with this prefix are sent even when an organisation has email notifications off. */
    public const PREFIX = 'account.';

    public function __construct(private readonly TenantContext $context, private readonly NotificationDispatcher $dispatcher)
    {
    }

    public function loginCreated(User $user, string $password): void
    {
        $this->queue($user, 'login_created', 'Your ' . config('app.name') . ' login details', 'Your login is ready', [
            "Hi {$user->name},",
            'An administrator has created your login. Sign in with the email address and temporary password below.',
            "Email: {$user->email}",
            "Temporary password: {$password}",
            'You will be asked to choose a new password the first time you sign in. If you did not expect this email, tell your HR team.',
        ], '/login', 'Sign in');
    }

    public function passwordReset(User $user, string $password): void
    {
        $this->queue($user, 'password_reset', 'Your password was reset', 'Your password was reset', [
            "Hi {$user->name},",
            'An administrator has reset your password. Sign in with the temporary password below.',
            "Temporary password: {$password}",
            'You will be asked to choose a new password the first time you sign in. If you did not expect this email, tell your HR team.',
        ], '/login', 'Sign in');
    }

    public function resetLink(User $user, string $token): void
    {
        $minutes = config('auth.passwords.' . config('auth.defaults.passwords') . '.expire');
        $this->queue($user, 'reset_link', 'Reset your password', 'Reset your password', [
            "Hi {$user->name},",
            "Use the button below to choose a new password. The link works for {$minutes} minutes.",
            'If you did not ask for this, ignore this email. Your password stays the same.',
        ], '/reset-password?' . http_build_query(['token' => $token, 'email' => $user->email]), 'Choose a new password');
    }

    /** @param  list<string>  $lines */
    private function queue(User $user, string $event, string $subject, string $title, array $lines, string $link, string $action): void
    {
        $attributes = [
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'event' => self::PREFIX . $event,
            'channel' => 'email',
            'recipient' => $user->email,
            'subject' => $subject,
            'body' => $subject . ' (content hidden)',
            'variables' => [
                'title' => $title,
                'company' => $user->company_id ? $this->context->withoutScoping(fn () => Company::find($user->company_id)?->name) : null,
                'secret' => Crypt::encryptString(json_encode(['lines' => $lines, 'link' => $link, 'action' => $action])),
            ],
            'status' => 'queued',
            'next_attempt_at' => now(),
        ];

        // Platform admins belong to no organisation, so they can't have an outbox row: one try, after the response.
        if (! $user->company_id) {
            defer(fn () => rescue(fn () => (new MailGateway())->send(new NotificationLog($attributes), [])));

            return;
        }

        $log = $this->context->runAs($user->company_id, function () use ($user, $attributes) {
            // An older email still waiting carries a password or link that no longer works.
            NotificationLog::where('user_id', $user->id)->where('event', 'like', self::PREFIX . '%')->where('status', 'queued')
                ->update(['status' => 'skipped', 'error' => 'Replaced by a newer email.', 'variables' => null, 'next_attempt_at' => null]);

            return NotificationLog::create($attributes);
        });

        DB::afterCommit(fn () => defer(fn () => $this->context->runAs($log->company_id, fn () => $this->dispatcher->deliverIds([$log->id]))));
    }
}
