<?php

namespace App\Support\Billing;

use App\Models\Company;

/**
 * Plan-gated modules. A feature key names a module a subscription plan can
 * include; the `feature:` route middleware and the SPA both read from here.
 */
final class Features
{
    public const ALL = [
        'core' => 'Employees, organisation, basic attendance and leave',
        'self_service' => 'Employee self-service portal',
        'geofence' => 'Geo-fenced web and mobile attendance',
        'mobile_app' => 'PeopleNex mobile app (Android)',
        'biometric' => 'Biometric device integration',
        'shifts' => 'Shift rosters and rotations',
        'shift_swaps' => 'Shift swaps between colleagues',
        'payroll' => 'Payroll engine and payslips',
        'statutory' => 'PF, ESI, PT, TDS and compliance reports',
        'tax_declarations' => 'Employee tax declarations (80C, HRA)',
        'certificates' => 'Letters and certificates',
        'notifications' => 'SMS and WhatsApp notifications',
        'helpdesk' => 'Employee helpdesk tickets',
        'insights' => 'AI insights and analytics',
        'audit_log' => 'Audit trail',
        'multi_branch' => 'More than one branch and separate legal entities',
        'enquiries' => 'Customer enquiries, with transfer when staff are absent',
    ];

    /** In the plan, but off until the organisation switches it on: feature => company setting. */
    public const OPT_IN = ['enquiries' => 'enquiries.enabled'];

    /** @return list<string> */
    public static function enabledFor(Company $company): array
    {
        return array_values(array_filter(self::inPlan($company),
            fn (string $f) => ! isset(self::OPT_IN[$f]) || $company->setting(self::OPT_IN[$f], false)));
    }

    /** @return list<string> */
    public static function inPlan(Company $company): array
    {
        $resolver = self::resolver();

        return $resolver ? $resolver->enabledFor($company) : array_keys(self::ALL);
    }

    public static function has(Company $company, string $feature): bool
    {
        return in_array($feature, self::enabledFor($company), true);
    }

    public static function subscriptionSummary(Company $company): ?array
    {
        return self::resolver()?->summary($company);
    }

    /** Set by the billing module once installed; until then every feature is on. */
    private static function resolver(): ?object
    {
        return app()->bound('billing.features') ? app('billing.features') : null;
    }
}
