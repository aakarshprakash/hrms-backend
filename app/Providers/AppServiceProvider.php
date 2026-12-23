<?php

namespace App\Providers;

use App\Models\Employee;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\HtmlPurifierService;
use App\Support\Tenancy\TenantAwarePresenceVerifier;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Schema\Builder;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends AuthServiceProvider
{
    protected $policies = [
        Employee::class => EmployeePolicy::class,
    ];

    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
        $this->app->scoped(\App\Services\Leave\LeaveYear::class);
        $this->app->scoped(\App\Services\Notifications\Notifier::class);

        // Subscriptions decide which modules and quotas a tenant has (see Features / Limits).
        // With billing.enforce off (single-client mode) the alias is not bound: every module
        // is on, there are no quotas and no trial/plan notices.
        $this->app->scoped(\App\Services\Billing\BillingFeatureResolver::class);
        if (config('billing.enforce')) {
            $this->app->alias(\App\Services\Billing\BillingFeatureResolver::class, 'billing.features');
        }

        $this->app->singleton(HtmlPurifierService::class, function () {
            return new HtmlPurifierService();
        });

        // Every exists:/unique: rule becomes tenant-aware.
        $this->app->extend('validation.presence', function ($verifier, $app) {
            return new TenantAwarePresenceVerifier($app['db']);
        });
    }

    public function boot(): void
    {
        Builder::defaultStringLength(191);
        // SMTP saved in the platform admin portal replaces the .env mailer.
        \App\Support\Mail\SmtpSettings::applyPlatformDefault();
        $this->registerPolicies();

        // An exit's F&F settlement closes once the payroll run paying it is finalized (or paid).
        \App\Models\PayrollRun::updated(function (\App\Models\PayrollRun $run) {
            if ($run->wasChanged('status') && in_array($run->status, ['finalized', 'paid'], true)) {
                app(\App\Services\Exits\ExitWorkflow::class)->closeForRun($run);
            }
        });

        // Platform abilities belong to the platform operator alone. Inside a
        // tenant, the tenant admin (and the platform admin in support mode)
        // may do anything; tenant isolation is enforced by the data layer,
        // not by this grant.
        Gate::before(function (User $user, string $ability) {
            if (str_starts_with($ability, 'platform.')) {
                return $user->isPlatformAdmin();
            }

            if ($user->isPlatformAdmin() || $user->isTenantAdmin()) {
                return true;
            }

            return null;
        });

        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by($email . '|' . $request->ip())
                    ->response(self::logBlocked('login_throttled', 'per_email_ip', $email . '|' . $request->ip())),
                Limit::perMinute(30)->by($request->ip())
                    ->response(self::logBlocked('login_throttled', 'per_ip', (string) $request->ip())),
                // Caps guesses against one account spread across many IPs.
                Limit::perHour(20)->by('login-email|' . $email)
                    ->response(self::logBlocked('login_throttled', 'per_email_hourly', $email)),
            ];
        });

        RateLimiter::for('signup', fn (Request $request) => Limit::perHour(5)->by($request->ip()));

        // Second login step: 5 guesses a minute per challenge and per IP.
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by($key = '2fa|' . hash('sha256', (string) $request->input('challenge_token')))
                ->response(self::logBlocked('two_factor_throttled', 'per_challenge', $key)),
            Limit::perMinute(5)->by($key = '2fa-ip|' . $request->ip())
                ->response(self::logBlocked('two_factor_throttled', 'per_ip', $key)),
        ]);

        // Password / code re-checks by a signed-in user (step-up, 2FA changes).
        RateLimiter::for('confirm', fn (Request $request) => [
            Limit::perMinute(5)->by($key = 'confirm|' . ($request->user()?->id ?: $request->ip()))
                ->response(self::logBlocked('two_factor_throttled', 'confirm_per_user', $key)),
            Limit::perMinute(20)->by($key = 'confirm-ip|' . $request->ip())
                ->response(self::logBlocked('two_factor_throttled', 'confirm_per_ip', $key)),
        ]);

        // Sign-up codes: a few sends / guesses per email, and a ceiling per IP.
        RateLimiter::for('signup-otp', fn (Request $request) => [
            Limit::perHour(10)->by('otp|' . strtolower((string) $request->input('email'))),
            Limit::perHour(30)->by('otp-ip|' . $request->ip()),
        ]);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));

        // Idle timeout needs the token's last use from before Sanctum stamps it.
        \Illuminate\Support\Facades\Event::listen(\Laravel\Sanctum\Events\TokenAuthenticated::class, [\App\Http\Middleware\EnforceIdleTimeout::class, 'remember']);
    }

    /** Limit response: log the blocked attempt, then the same 429 Laravel sends without a callback. */
    private static function logBlocked(string $event, string $limit, string $key): \Closure
    {
        return function (Request $request, array $headers) use ($event, $limit, $key) {
            \App\Support\Auth\SecurityAudit::throttled($event, $limit, $key);

            throw new \Illuminate\Http\Exceptions\ThrottleRequestsException('Too Many Attempts.', null, $headers);
        };
    }
}
