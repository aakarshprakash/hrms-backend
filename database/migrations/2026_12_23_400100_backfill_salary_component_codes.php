<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pay components created before codes existed have code NULL, so "Set from monthly gross" (which
 * needs BASIC / HRA / CONV / SPL) refuses them. Give the standard earnings their code where the
 * name is unambiguous: exact name (trimmed, any case), one match in the branch, code not taken.
 * Idempotent; never touches a component that already has a code.
 */
return new class extends Migration
{
    private const CODES = [
        'BASIC' => ['basic salary', 'basic'],
        'HRA' => ['hra', 'house rent allowance'],
        'CONV' => ['conveyance allowance', 'conveyance'],
        'SPL' => ['special allowance'],
    ];

    public function up(): void
    {
        $components = DB::table('salary_components')->get(['id', 'branch_id', 'name', 'code', 'type']);

        foreach ($components->groupBy('branch_id') as $branchComponents) {
            foreach (self::CODES as $code => $names) {
                if ($branchComponents->contains(fn ($c) => strcasecmp(trim((string) $c->code), $code) === 0)) {
                    continue;
                }
                $matches = $branchComponents->filter(fn ($c) => trim((string) $c->code) === '' && $c->type === 'earning'
                    && in_array(mb_strtolower(trim((string) $c->name)), $names, true));
                if ($matches->count() === 1) {
                    DB::table('salary_components')->where('id', $matches->first()->id)
                        ->where(fn ($q) => $q->whereNull('code')->orWhere('code', ''))
                        ->update(['code' => $code]);
                }
            }
        }
    }

    public function down(): void
    {
        // Codes set here are indistinguishable from codes set by hand; nothing to undo.
    }
};
