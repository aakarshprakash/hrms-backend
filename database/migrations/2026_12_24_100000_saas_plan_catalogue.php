<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;

/**
 * SaaS relaunch: the Free plan, and feature keys split out of existing ones
 * (shift_swaps from shifts; tax_declarations, helpdesk new). Paid plans gain
 * the new keys. The founding plan keeps exactly the modules its customers
 * see today (helpdesk, AI insights, shift swaps and tax declarations were
 * hidden for them). Plans a platform admin edited keep their prices.
 */
return new class extends Migration
{
    private const PAID_ADDITIONS = [
        'starter' => ['shift_swaps', 'helpdesk'],
        'growth' => ['shift_swaps', 'helpdesk', 'tax_declarations'],
        'enterprise' => ['shift_swaps', 'helpdesk', 'tax_declarations'],
    ];

    public function up(): void
    {
        foreach (self::PAID_ADDITIONS as $code => $keys) {
            $plan = Plan::where('code', $code)->first();
            $plan?->update(['features' => array_values(array_unique(array_merge((array) $plan->features, $keys)))]);
        }

        $legacy = Plan::where('code', 'legacy')->first();
        $legacy?->update(['features' => array_values(array_diff((array) $legacy->features, ['insights']))]);

        // Production deploys run only migrate, so create any catalogue plan that's missing.
        foreach (config('billing.plans', []) as $code => $p) {
            if (Plan::where('code', $code)->exists()) {
                continue;
            }
            Plan::create([
                'code' => $code,
                'name' => $p['name'],
                'description' => $p['description'] ?? null,
                'base_price' => $p['base_price'] ?? 0,
                'per_employee_price' => $p['per_employee_price'] ?? 0,
                'included_employees' => $p['included_employees'] ?? 0,
                'features' => $p['features'] ?? [],
                'limits' => $p['limits'] ?? [],
                'is_public' => $p['is_public'] ?? true,
                'is_active' => true,
                'sort_order' => $p['sort_order'] ?? 0,
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::PAID_ADDITIONS as $code => $keys) {
            $plan = Plan::where('code', $code)->first();
            $plan?->update(['features' => array_values(array_diff((array) $plan->features, $keys))]);
        }

        $legacy = Plan::where('code', 'legacy')->first();
        $legacy?->update(['features' => array_values(array_unique(array_merge((array) $legacy->features, ['insights'])))]);
        // The Free plan stays: subscriptions may point at it.
    }
};
