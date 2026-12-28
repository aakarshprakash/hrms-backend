<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Fluent;

/**
 * A legal entity inside the tenant (one client group may run several
 * businesses, each with its own PAN, TAN, PF/ESI codes, PT registration and
 * salary account). Branches belong to a business.
 *
 * identity() / identityFor() are the ONE place that answers "whose legal
 * name and registrations go on this document": the business's own fields,
 * each falling back to the company's. The result is company-shaped (name,
 * legal_name, address_line1.., logo_path, statutory[...]) so views written
 * for a Company render it unchanged.
 */
class Business extends Model
{
    use Audited, BelongsToCompany;

    protected string $auditLog = 'organisation';

    protected array $tenantParents = [];

    /** Business columns that override the company's statutory JSON keys. */
    public const STATUTORY_KEYS = ['pan', 'tan', 'pf_establishment_code', 'esi_employer_code', 'pt_registration', 'gstin'];

    private const ADDRESS_KEYS = ['address_line1', 'address_line2', 'city', 'state', 'postal_code'];

    protected $fillable = [
        'company_id', 'name', 'legal_name', 'pan', 'tan', 'pf_establishment_code', 'esi_employer_code',
        'pt_registration', 'gstin', 'address_line1', 'address_line2', 'city', 'state', 'postal_code',
        'salary_debit_account', 'bank_name', 'bank_ifsc', 'logo_path', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function branches()
    {
        return $this->hasMany(Branch::class);
    }

    public static function forBranch(Branch|int|null $branch): ?self
    {
        $businessId = $branch instanceof Branch ? $branch->business_id
            : ($branch ? Branch::whereKey($branch)->value('business_id') : null);

        return $businessId ? static::find($businessId) : null;
    }

    /** Legal identity for documents about $branch (business, else company). */
    public static function identityFor(Branch|int|null $branch, ?Company $company = null): Fluent
    {
        $business = static::forBranch($branch);
        $company ??= $business?->company ?? ($branch instanceof Branch ? $branch->company : null)
            ?? app(\App\Support\Tenancy\TenantContext::class)->company();

        return $business ? $business->identity($company) : static::companyIdentity($company);
    }

    /** One business for these branches, or null when they span several (or none is set). */
    public static function soleBusinessIdFor(?array $branchIds): ?int
    {
        $ids = Branch::when($branchIds !== null, fn ($q) => $q->whereIn('id', $branchIds))
            ->distinct()->pluck('business_id');

        return $ids->count() === 1 ? $ids->first() : null;
    }

    /** Branch ids of this business that $user may access (never wider than their own access). */
    public function accessibleBranchIds(User $user): array
    {
        $own = $user->accessibleBranchIds();

        return $this->branches()->withoutGlobalScope(BranchScope::class)
            ->when($own !== null, fn ($q) => $q->whereIn('id', $own))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function identity(?Company $company = null): Fluent
    {
        $base = static::companyIdentity($company ?? $this->company);

        $hasAddress = collect(self::ADDRESS_KEYS)->contains(fn ($k) => filled($this->{$k}));
        $overrides = collect(self::STATUTORY_KEYS)->mapWithKeys(fn ($k) => [$k => $this->{$k}])->filter(fn ($v) => filled($v))->all();

        return new Fluent(array_merge($base->toArray(), [
            'business_id' => $this->id,
            'name' => $this->name,
            'legal_name' => $this->legal_name ?: $this->name,
            'logo_path' => $this->logo_path ?: $base->logo_path,
            'salary_debit_account' => $this->salary_debit_account,
            'bank_name' => $this->bank_name,
            'bank_ifsc' => $this->bank_ifsc,
            'statutory' => array_merge($base->statutory ?? [], $overrides),
        ], $hasAddress ? collect(self::ADDRESS_KEYS)->mapWithKeys(fn ($k) => [$k => $this->{$k}])->all() : []));
    }

    private static function companyIdentity(?Company $company): Fluent
    {
        return new Fluent(($company?->only([
            'name', 'legal_name', 'address_line1', 'address_line2', 'city', 'state', 'postal_code',
            'phone', 'email', 'website', 'logo_path', 'fiscal_year_start_month',
        ]) ?? []) + ['business_id' => null, 'statutory' => $company?->statutory ?? [],
            'salary_debit_account' => null, 'bank_name' => null, 'bank_ifsc' => null]);
    }
}
