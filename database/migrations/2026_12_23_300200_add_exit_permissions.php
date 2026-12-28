<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * exits.manage (prepare exits and settlements) goes to HR and Branch Admin;
 * exits.approve to every role that can already finalize payroll.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (['exits.manage', 'exits.approve'] as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        }
        $id = fn (string $name) => DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');

        $manageRoles = DB::table('roles')->whereIn('name', ['hr', 'branch_admin'])->pluck('id');
        $approveRoles = DB::table('role_has_permissions')->where('permission_id', $id('payroll.finalize'))->pluck('role_id');

        foreach ([[$id('exits.manage'), $manageRoles], [$id('exits.approve'), $approveRoles]] as [$permissionId, $roleIds]) {
            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        Cache::forget(config('permission.cache.key', 'spatie.permission.cache'));
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', ['exits.manage', 'exits.approve'])->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        Cache::forget(config('permission.cache.key', 'spatie.permission.cache'));
    }
};
