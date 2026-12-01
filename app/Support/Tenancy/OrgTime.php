<?php

namespace App\Support\Tenancy;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Scopes\BranchScope;

/**
 * The timezone an organisation lives in, for "today" and clock times shown to owners.
 *
 * Organisations are created with the column default (UTC) and most never change it, while
 * their branches carry the real zone (e.g. Asia/Kolkata). Using UTC would put the 10:30
 * summary at 16:00 in India and show yesterday's team before 05:30 -- so when the
 * organisation is still on UTC, the zone most of its branches use wins.
 */
final class OrgTime
{
    public static function zone(?Company $company): string
    {
        $tz = $company?->timezone;
        if ($tz && $tz !== 'UTC') {
            return $tz;
        }
        if (! $company) {
            return config('app.timezone');
        }

        $branchZone = app(TenantContext::class)->withoutScoping(fn () => Branch::withoutGlobalScope(BranchScope::class)
            ->where('company_id', $company->id)->whereNotNull('timezone')->where('timezone', '!=', 'UTC')
            ->selectRaw('timezone, COUNT(*) as n')->groupBy('timezone')->orderByDesc('n')->value('timezone'));

        return $branchZone ?: ($tz ?: config('app.timezone'));
    }
}
