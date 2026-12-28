<?php

namespace App\Support\Tenancy;

use App\Models\Branch;

/**
 * `?business_id=` on a read request: narrows every branch-owned listing to
 * that business's branches. Applied centrally by BranchScope (branch-owned
 * models) and VisibleThroughEmployee (employee-owned records), so it only
 * ever intersects with what the user may already see -- it never widens
 * access. Writes ignore it, so a stray parameter can't hide a record being
 * updated.
 */
final class BusinessFilter
{
    private const MEMO = '_business_filter_branch_ids';

    /** @return list<int>|null branch ids of the requested business, or null when none is requested */
    public static function branchIds(): ?array
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();
        if (! $request->isMethod('GET') || ! $request->filled('business_id')) {
            return null;
        }

        if (! $request->attributes->has(self::MEMO)) {
            // Tenant-scoped: a business id of another tenant matches no branch, so the list is empty.
            $ids = Branch::where('business_id', (int) $request->query('business_id'))->pluck('id')->map(fn ($id) => (int) $id)->all();
            $request->attributes->set(self::MEMO, $ids);
        }

        return $request->attributes->get(self::MEMO);
    }
}
