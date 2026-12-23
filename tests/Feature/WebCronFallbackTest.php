<?php

namespace Tests\Feature;

use App\Http\Middleware\RunOverdueJobs;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class WebCronFallbackTest extends TestCase
{
    private function afterRequest(): void
    {
        (new RunOverdueJobs())->terminate(Request::create('/api/me'), new Response());
    }

    public function test_pulls_punches_at_most_every_five_minutes_while_the_server_cron_is_down(): void
    {
        config(['app.web_cron_fallback' => true]);
        Cache::forget('scheduler:last_run');

        $this->afterRequest();
        $first = Cache::get('web-cron:biometric:sync');
        $this->assertNotNull($first);
        $this->assertNotNull(Cache::get('web-cron:attendance:mark-absentees'));

        $this->travel(2)->minutes();
        $this->afterRequest();
        $this->assertSame($first, Cache::get('web-cron:biometric:sync')); // not again within 5 minutes

        $this->travel(4)->minutes();
        $this->afterRequest();
        $this->assertNotSame($first, Cache::get('web-cron:biometric:sync'));
    }

    public function test_runs_for_every_company_even_when_the_request_set_a_tenant(): void
    {
        config(['app.web_cron_fallback' => true]);
        Cache::forget('scheduler:last_run');
        $seen = 'not run';
        Artisan::command('biometric:sync', function () use (&$seen) { $seen = app(TenantContext::class)->id(); });
        app(TenantContext::class)->set(987);

        $this->afterRequest();

        $this->assertNull($seen); // no tenant inside the job: all companies
        $this->assertSame(987, app(TenantContext::class)->id()); // the request's own context is put back
    }

    public function test_does_nothing_while_the_scheduler_is_alive_or_when_switched_off(): void
    {
        config(['app.web_cron_fallback' => true]);
        Cache::forever('scheduler:last_run', now()->subMinute()->toIso8601String());
        $this->afterRequest();
        $this->assertNull(Cache::get('web-cron:biometric:sync'));

        config(['app.web_cron_fallback' => false]);
        Cache::forget('scheduler:last_run');
        $this->afterRequest();
        $this->assertNull(Cache::get('web-cron:biometric:sync'));
    }
}
