<?php

namespace App\Services\Billing;

use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\Billing\Features;
use App\Support\Tenancy\TenantContext;

/**
 * What a tenant's subscription unlocks (bound as 'billing.features', read by
 * Features / Limits and the SPA):
 *
 *  - live subscription (trialing / active / past due): its plan's modules
 *    and quotas;
 *  - trial over, cancelled or lapsed: the Free plan's modules and quotas, so
 *    people keep punching in and every record is kept;
 *  - no subscription record at all: everything, as before billing existed.
 */
class BillingFeatureResolver
{
    /** @var array<int, ?Subscription> */
    private array $subscriptions = [];

    private ?Plan $freePlan = null;

    private bool $freePlanLoaded = false;

    public function subscriptionFor(Company $company): ?Subscription
    {
        if (! array_key_exists($company->id, $this->subscriptions)) {
            $this->subscriptions[$company->id] = app(TenantContext::class)->withoutScoping(
                fn () => Subscription::with('plan')->where('company_id', $company->id)->latest('id')->first()
            );
        }

        return $this->subscriptions[$company->id];
    }

    /** @return list<string> */
    public function enabledFor(Company $company): array
    {
        $subscription = $this->subscriptionFor($company);

        if (! $subscription) {
            return array_keys(Features::ALL);
        }

        $features = $subscription->isLive()
            ? (array) ($subscription->plan?->features ?? [])
            : (array) ($this->freePlan()?->features ?? config('billing.free_features', ['core']));

        return array_values(array_intersect(array_keys(Features::ALL), $features));
    }

    public function limitFor(Company $company, string $resource): ?int
    {
        $subscription = $this->subscriptionFor($company);

        if (! $subscription) {
            return null;
        }

        return $subscription->isLive() ? $subscription->plan?->limit($resource) : $this->freePlan()?->limit($resource);
    }

    /** The plan an organisation without a live subscription falls back to. */
    public function freePlan(): ?Plan
    {
        if (! $this->freePlanLoaded) {
            $this->freePlan = Plan::where('code', config('billing.free_plan', 'free'))->first();
            $this->freePlanLoaded = true;
        }

        return $this->freePlan;
    }

    public function summary(Company $company): ?array
    {
        $s = $this->subscriptionFor($company);

        if (! $s) {
            return null;
        }

        $onFree = ! $s->isLive();

        return [
            'plan' => $onFree ? config('billing.free_plan', 'free') : $s->plan?->code,
            'plan_name' => $onFree ? ($this->freePlan()?->name ?? 'Free') : $s->plan?->name,
            'on_free_plan' => $onFree || $s->plan?->code === config('billing.free_plan', 'free'),
            'trial_plan_name' => $s->status === 'trialing' ? $s->plan?->name : null,
            'status' => $s->status,
            'billing_cycle' => $s->billing_cycle,
            'trial_started_at' => $s->created_at?->toIso8601String(),
            'trial_ends_at' => $s->trial_ends_at?->toIso8601String(),
            'trial_days_left' => $s->trialDaysLeft(),
            'plan_confirmed' => $s->plan_confirmed_at !== null,
            'current_period_end' => $s->current_period_end?->toDateString(),
            'cancel_at_period_end' => (bool) $s->cancel_at_period_end,
        ];
    }

    public function forget(int $companyId): void
    {
        unset($this->subscriptions[$companyId]);
    }

    /** After a plan's modules change, every cached subscription is stale. */
    public function forgetAll(): void
    {
        $this->subscriptions = [];
        $this->freePlanLoaded = false;
    }
}
