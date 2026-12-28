<?php

namespace App\Support\Auth;

use App\Mail\NewDeviceLoginMail;
use App\Models\Activity;
use App\Models\Employee;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Security trail on the `security` audit log (the one 2FA and role changes
 * use): sign-ins, sessions, exports and sensitive-data views. Each entry
 * carries the caller's IP and device so the audit page can answer "who,
 * from where".
 */
final class SecurityAudit
{
    public const LOG = 'security';

    public static function log(string $event, string $description, ?Model $causer = null, ?Model $subject = null, array $properties = []): void
    {
        $request = request();
        $logger = activity(self::LOG)->event($event)->withProperties($properties + [
            'ip' => $request->ip(),
            'device' => DeviceLabel::from($request->userAgent()),
        ]);

        if ($causer) {
            $logger->causedBy($causer);
        }
        if ($subject) {
            $logger->performedOn($subject);
        }

        $logger->log($description);
    }

    /** A file or report left the system: who (the caller), what, with which filters and how many rows. */
    public static function export(Request $request, string $what, array $filters = [], ?int $rows = null, ?Model $subject = null): void
    {
        self::log('data_export', "Exported {$what}", $request->user(), $subject, [
            'export' => $what,
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            'rows' => $rows,
        ]);
    }

    /**
     * Someone saw another person's PAN / Aadhaar / bank number. Throttled to one
     * entry per viewer and employee (or list) per window, so browsing doesn't flood the log.
     */
    public static function piiViewed(User $viewer, ?Employee $employee, array $properties = []): void
    {
        if ($employee && $employee->id === $viewer->employee_id) {
            return;
        }

        $minutes = (int) config('security.audit.pii_view_throttle_minutes', 60);
        $key = 'pii-viewed:' . $viewer->id . ':' . ($employee?->id ?? 'list');
        if (! Cache::add($key, true, now()->addMinutes($minutes))) {
            return;
        }

        self::log('pii_viewed', $employee ? 'Viewed sensitive details of ' . $employee->full_name : 'Viewed sensitive details in the employee list',
            $viewer, $employee, $properties);
    }

    /**
     * Before the current login is recorded: email the user when this device + IP
     * hasn't signed in to their account within the look-back window, including their
     * first-ever sign-in (so every existing user gets one at their first login after
     * this shipped). Best effort: never throws, the mail goes out after the response.
     */
    public static function alertIfNewDevice(User $user, string $device, ?string $ip): void
    {
        try {
            $days = (int) config('security.session.new_device_lookback_days', 90);
            $logins = fn () => Activity::query()->where('log_name', self::LOG)->where('event', 'login')
                ->where('causer_type', $user->getMorphClass())->where('causer_id', $user->getKey());

            [$hasHistory, $known] = app(TenantContext::class)->withoutScoping(fn () => [
                $logins()->exists(),
                $logins()->where('created_at', '>=', now()->subDays($days))
                    ->where('properties->device', $device)->where('properties->ip', $ip)->exists(),
            ]);

            if ($known || ! $user->email) {
                return;
            }

            $first = ! $hasHistory;
            self::log('new_device_login', $first ? "First sign-in ({$device})" : "Sign-in from a new device ({$device})", $user, $user,
                ['device' => $device, 'ip' => $ip, 'first_sign_in' => $first]);

            $at = now();
            $once = 'new-device-mail:' . bin2hex(random_bytes(8));   // the callback can fire again on later requests in one process (tests)
            dispatch(function () use ($user, $device, $ip, $at, $first, $once) {
                if (! Cache::add($once, true, now()->addMinutes(5))) {
                    return;
                }
                try {
                    Mail::to($user->email)->send(new NewDeviceLoginMail($user->name, $device, (string) $ip, $at, $first));
                } catch (\Throwable $e) {
                    report($e);
                }
            })->afterResponse();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * A rate limiter refused a sign-in, 2FA or confirm attempt: which limit, the email as
     * typed, and the account when known. At most one entry per limit key (e.g. email + IP)
     * a minute, so an attack can't flood the log. Never throws: the 429 goes out regardless.
     */
    public static function throttled(string $event, string $limit, string $key): void
    {
        try {
            if (! Cache::add('throttled:' . sha1($event . '|' . $limit . '|' . $key), true, now()->addMinute())) {
                return;
            }

            $request = request();
            $email = $request->filled('email') ? mb_substr(strtolower((string) $request->input('email')), 0, 191) : null;
            $challengeUserId = $request->filled('challenge_token') ? TwoFactor::challengeUserId((string) $request->input('challenge_token')) : null;
            $user = $request->user()
                ?? ($challengeUserId ? app(TenantContext::class)->withoutScoping(fn () => User::find($challengeUserId)) : null);

            self::log($event, 'Blocked: too many attempts', $user, $user, array_filter(['email' => $email, 'limit' => $limit]));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
