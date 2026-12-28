<?php

namespace App\Services\Notifications;

use App\Models\Company;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\NotificationLog;
use App\Models\NotificationSetting;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Notifications\InAppNotification;
use App\Support\Billing\Features;
use App\Support\Notifications\NotificationEvents;
use App\Support\Notifications\NotificationMessage;
use App\Support\Phone;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/**
 * Sends a notification to people, on every channel the tenant has chosen
 * for that event (and the person hasn't opted out of):
 *
 *  - in-app: written straight away;
 *  - email / SMS / WhatsApp: queued in the notification outbox and sent
 *    after the response (the scheduler retries anything left over).
 *
 * Nothing is sent for work that is rolled back: everything waits for the
 * surrounding transaction to commit. Failures here never break the action
 * that triggered them.
 */
class Notifier
{
    /** @var array<int, NotificationSetting> */
    private array $settings = [];

    public function __construct(private NotificationDispatcher $dispatcher, private ExpoPush $push, private FcmPush $fcm)
    {
    }

    /** @param  iterable<User>|User|null  $users */
    public function send(iterable|User|null $users, ?NotificationMessage $message): void
    {
        $users = collect($users instanceof User ? [$users] : ($users ?? []))->filter()->unique('id')->values();

        if ($users->isEmpty() || ! $message || ! NotificationEvents::exists($message->event)) {
            return;
        }

        DB::afterCommit(function () use ($users, $message) {
            $queued = [];
            $devices = collect();
            // One query for everyone's phones / browsers, not one per recipient.
            $tokens = DeviceToken::whereIn('user_id', $users->pluck('id'))->get()->groupBy('user_id');
            foreach ($users as $user) {
                try {
                    array_push($queued, ...$this->deliverTo($user, $message, $devices, $tokens->get($user->id, collect())));
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if ($queued) {
                defer(fn () => $this->dispatcher->deliverIds($queued));
            }
            if ($devices->isNotEmpty()) {
                // Phones register Expo tokens (Expo relays to FCM / APNs); browsers register raw FCM tokens.
                [$expo, $fcm] = $devices->partition(fn (DeviceToken $d) => str_starts_with($d->token, 'Expo'));
                defer(function () use ($expo, $fcm, $message) {
                    $this->push->send($expo->values(), $message);
                    $this->fcm->send($fcm->values(), $message);
                });
            }
        });
    }

    /**
     * For an employee, whether or not they have a login: with one, exactly as send();
     * without one (shop-floor staff often never sign in), the SMS / WhatsApp the
     * organisation chose for the event go straight to the phone on their record.
     */
    public function sendToEmployee(Employee $employee, ?NotificationMessage $message): void
    {
        if (! $message || ! NotificationEvents::exists($message->event)) {
            return;
        }

        $user = $employee->user_id ? User::find($employee->user_id) : User::where('employee_id', $employee->id)->first();
        if ($user && $user->is_active !== false) {
            $this->send($user, $message);

            return;
        }

        DB::afterCommit(function () use ($employee, $message) {
            try {
                $ids = $this->queueExternal((int) $employee->company_id, null, $employee->email, $employee->phone, [], $message, ['sms', 'whatsapp']);
                if ($ids) {
                    defer(fn () => $this->dispatcher->deliverIds($ids));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @param  Collection<int, DeviceToken>  $devices  collects the phones to push to
     * @param  Collection<int, DeviceToken>  $userDevices  this person's registered phones / browsers
     * @return list<int> outbox ids queued for external channels
     */
    private function deliverTo(User $user, NotificationMessage $message, Collection $devices, Collection $userDevices): array
    {
        if (! $user->company_id || $user->is_active === false) {
            return [];
        }

        $settings = $this->settings[$user->company_id] ??= NotificationSetting::for($user->company_id);
        $channels = $settings->channelsFor($message->event);
        $preferences = (array) ($user->notification_preferences ?? []);

        if (in_array('in_app', $channels, true)) {
            $user->notify(new InAppNotification($message));

            // Phones and browsers mirror the bell as push notifications, unless the person opted out.
            if (($preferences['push'] ?? true) !== false) {
                $devices->push(...$userDevices->all());
            }
        }

        return $this->queueExternal((int) $user->company_id, $user->id, $user->email, $this->phoneOf($user), $preferences, $message);
    }

    /**
     * Email / SMS / WhatsApp rows in the outbox for one recipient, per the organisation's choices.
     *
     * @param  list<string>  $only  limit to these channels
     * @return list<int>
     */
    private function queueExternal(int $companyId, ?int $userId, ?string $email, ?string $phone, array $preferences, NotificationMessage $message, array $only = NotificationEvents::EXTERNAL): array
    {
        $settings = $this->settings[$companyId] ??= NotificationSetting::for($companyId);
        $channels = $settings->channelsFor($message->event);

        $ids = [];
        foreach (array_intersect(NotificationEvents::EXTERNAL, $only) as $channel) {
            if (! in_array($channel, $channels, true) || ! $settings->channelEnabled($channel)
                || ($preferences[$channel] ?? true) === false) {
                continue;
            }
            if ($channel !== 'email' && ! $this->planAllowsMessaging($companyId)) {
                continue;
            }

            $recipient = $channel === 'email' ? $email : Phone::e164($phone);
            if (! $recipient) {
                continue;
            }

            $template = $channel === 'email' ? null : $settings->templateFor($message->event, $channel);
            $needsTemplate = in_array($settings->providerFor($channel), ['msg91', 'meta'], true);

            $log = NotificationLog::create([
                'company_id' => $companyId,
                'user_id' => $userId,
                'event' => $message->event,
                'channel' => $channel,
                'recipient' => $recipient,
                'subject' => $channel === 'email' ? $message->subject() : null,
                'body' => $message->text(),
                'template' => $template,
                'variables' => [
                    'params' => $message->params, 'title' => $message->title, 'lines' => $message->lines,
                    'link' => $message->link, 'action' => $message->actionLabel, 'company' => $message->companyName,
                ],
                // Template-only providers can't send free text: record why nothing went out.
                'status' => $needsTemplate && ! $template ? 'skipped' : 'queued',
                'error' => $needsTemplate && ! $template ? "No {$channel} template is set for this event." : null,
                'next_attempt_at' => now(),
            ]);

            if ($log->status === 'queued') {
                $ids[] = $log->id;
            }
        }

        return $ids;
    }

    private function phoneOf(User $user): ?string
    {
        return $user->phone ?: ($user->employee_id
            ? Employee::withoutGlobalScope(BranchScope::class)->whereKey($user->employee_id)->value('phone')
            : null);
    }

    private function planAllowsMessaging(int $companyId): bool
    {
        $company = app(TenantContext::class)->withoutScoping(fn () => Company::find($companyId));

        return $company !== null && Features::has($company, 'notifications');
    }
}
