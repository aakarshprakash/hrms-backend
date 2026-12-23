<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safety net for a server whose cron job isn't running: after the response
 * has gone out, pull device punches (every 5 minutes) and close attendance
 * days (hourly) on the back of ordinary API traffic. Does nothing while the
 * real scheduler is alive (its heartbeat is fresh). Off: WEB_CRON_FALLBACK=false.
 */
class RunOverdueJobs
{
    /** The scheduler writes its heartbeat every minute; older than this means it isn't running. */
    private const STALE_AFTER_SECONDS = 180;

    /** command => minimum seconds between runs */
    private const JOBS = [
        'biometric:sync' => 300,
        'attendance:mark-absentees' => 3600,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! config('app.web_cron_fallback') || self::schedulerAlive() || ! $this->responseAlreadySent()) {
            return;
        }
        ignore_user_abort(true);

        foreach (self::JOBS as $command => $every) {
            // Cache::add is atomic: one request per interval wins, the rest skip.
            if (! Cache::add("web-cron:{$command}", now()->toIso8601String(), $every)) {
                continue;
            }
            try {
                @set_time_limit(300);
                // Every company, as cron would: never the requester's tenant only.
                app(TenantContext::class)->runAs(null, fn () => Artisan::call($command));
                Log::info("Web fallback ran {$command}: the server cron is not running.");
            } catch (\Throwable $e) {
                Log::warning("Web fallback {$command} failed: {$e->getMessage()}");
            }
        }
    }

    /**
     * Only where the client already has its response (PHP-FPM / LiteSpeed close the
     * connection before terminate runs); elsewhere the job would hold the user's request open.
     */
    protected function responseAlreadySent(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request') || app()->runningUnitTests();
    }

    public static function schedulerAlive(): bool
    {
        $last = Cache::get('scheduler:last_run');

        return $last && Carbon::parse($last)->diffInSeconds(now(), true) < self::STALE_AFTER_SECONDS;
    }
}
