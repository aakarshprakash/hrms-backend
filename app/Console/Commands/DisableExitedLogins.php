<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\EmployeeExit;
use App\Services\Exits\ExitWorkflow;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Initiating an exit leaves the login working; it stops the day after the last working day
 * (company time). Closing the settlement earlier does the same. Idempotent.
 */
class DisableExitedLogins extends Command
{
    protected $signature = 'exits:disable-logins {--company= : Only this company id}';

    protected $description = 'Disable logins of employees whose last working day has passed';

    public function handle(ExitWorkflow $workflow, TenantContext $context): int
    {
        $companies = $context->withoutScoping(fn () => Company::query()
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))
            ->get(['id', 'timezone']));

        $failed = 0;
        foreach ($companies as $company) {
            // Organisations left on UTC live in their branches' zone (OrgTime), so logins stop at local midnight.
            $today = CarbonImmutable::now(\App\Support\Tenancy\OrgTime::zone($company))->toDateString();
            try {
                $count = $context->runAs($company->id, fn () => EmployeeExit::whereNotIn('status', ['cancelled'])
                    ->whereNull('login_disabled_at')
                    ->where('last_working_day', '<', $today)
                    ->get()
                    ->each(fn (EmployeeExit $exit) => $workflow->disableLogin($exit))
                    ->count());
            } catch (\Throwable $e) {
                // Leavers elsewhere must still lose access; this one is retried next hour.
                report($e);
                $failed++;
                $this->error("Company {$company->id}: failed -- {$e->getMessage()}");

                continue;
            }
            if ($count) {
                $this->info("Company {$company->id}: {$count} exit login(s) disabled.");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
