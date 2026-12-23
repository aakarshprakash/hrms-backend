<?php

namespace App\Console\Commands;

use App\Models\BiometricConfig;
use App\Services\BiometricAttendanceService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SyncBiometricAttendance extends Command
{
    protected $signature = 'biometric:sync
        {--date= : Single date to sync (YYYY-MM-DD)}
        {--days=2 : Without --date: how many days back to fetch, counting today (2 = today and yesterday)}';

    protected $description = 'Pull attendance punches from each enabled branch biometric device provider';

    public function handle(BiometricAttendanceService $service, \App\Support\Tenancy\TenantContext $context): int
    {
        $configs = BiometricConfig::where('enabled', true)
            ->whereHas('branch.company', fn ($q) => $q->where('status', 'active'))
            ->with('branch')
            ->get();

        if ($configs->isEmpty()) {
            $this->info('No branch has biometric sync enabled.');
            return self::SUCCESS;
        }

        $days = max(1, min(31, (int) $this->option('days')));
        $failed = 0;
        foreach ($configs as $config) {
            // Dates in the branch's own timezone (the provider speaks local dates):
            // late uploads and night-shift out-punches after midnight still land on the right day.
            $tz = $config->branch?->timezone ?: 'Asia/Kolkata';
            $to = $this->option('date') ?: Carbon::today($tz)->toDateString();
            $from = $this->option('date') ?: Carbon::today($tz)->subDays($days - 1)->toDateString();
            try {
                $log = $context->runAs($config->company_id, fn () => $service->sync($config->branch, $from, $to));
                $this->info("[{$config->branch->name}] {$log->total_fetched} punch(es) fetched, {$log->matched_count} employee-day(s) processed, {$log->unmatched_count} unmatched code(s).");
            } catch (\Throwable $e) {
                // One branch failing must not stop the others; it is logged on the branch's sync history.
                $failed++;
                $this->error("[{$config->branch->name}] failed: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
