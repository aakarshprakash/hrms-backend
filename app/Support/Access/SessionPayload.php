<?php

namespace App\Support\Access;

use App\Models\Branch;
use App\Models\User;
use App\Support\Billing\Features;
use App\Support\Mobile\MobileAccess;
use App\Support\Tenancy\TenantContext;

/**
 * What the SPA needs to render a session: who the user is, what they may do
 * (effective permissions, not just role names), whose data they see, their
 * organisation, the branches they can switch between, and which modules the
 * organisation's plan includes. Shared by login and /auth/me.
 */
class SessionPayload
{
    public static function for(User $user): array
    {
        $context = app(TenantContext::class);
        $user->loadMissing(['employee.department:id,name', 'employee.designation:id,title', 'employee.branch:id,name', 'branch', 'roles']);

        $permissions = ($user->isTenantAdmin() || $user->isPlatformAdmin())
            ? PermissionCatalog::all()
            : $user->getAllPermissions()->pluck('name')->values()->all();

        $company = $context->company();

        $branches = $company
            ? Branch::with('company:id,name')
                ->when($user->accessibleBranchIds() !== null, fn ($q) => $q->whereIn('id', $user->accessibleBranchIds()))
                ->orderBy('name')
                ->get()
            : collect();

        return [
            'user' => array_merge($user->toArray(), [
                'roles' => $user->getRoleNames(),
                // Display label of the user's highest-ranked role, e.g. "Company Owner".
                'role_label' => $user->roles->sortByDesc(fn ($role) => RoleGrants::rankOfRole($role))->first()?->label,
                'permissions' => $permissions,
                'data_scope' => $user->dataScope(),
                'is_platform_admin' => $user->isPlatformAdmin(),
                'is_tenant_admin' => $user->isTenantAdmin(),
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'two_factor_required' => \App\Support\Auth\TwoFactor::required($user),
                // Web idle timeout, for the client-side warning; on `user` so the SPA store keeps it.
                'session_idle_minutes' => (int) config('security.session.idle_minutes', 30),
            ]),
            'company' => $company ? [
                'id' => $company->id,
                'name' => $company->name,
                'slug' => $company->slug,
                'industry' => $company->industry,
                'logo_url' => $company->logo_url,
                'status' => $company->status,
                'timezone' => $company->timezone,
                'currency_code' => $company->currency_code,
                'is_demo' => $company->is_demo,
                'onboarded' => $company->onboarded_at !== null,
            ] : null,
            'branches' => $branches,
            // Legal entities for the header picker: company-wide users see all, others only their branches' ones.
            'businesses' => $company
                ? \App\Models\Business::query()
                    ->when($user->accessibleBranchIds() !== null, fn ($q) => $q->whereIn('id', $branches->pluck('business_id')->filter()))
                    ->orderBy('name')->get(['id', 'name'])
                : [],
            'features' => $company ? Features::enabledFor($company) : [],
            'mobile_app' => $company ? MobileAccess::allowsCompany($company) : false,
            'subscription' => $company ? Features::subscriptionSummary($company) : null,
            'support_mode' => $user->isPlatformAdmin() && $company !== null,
        ];
    }
}
