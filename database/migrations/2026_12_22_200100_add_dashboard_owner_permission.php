<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * dashboard.owner: the Company Owner dashboard (per-business / per-branch
 * comparison). Tenant admins hold it implicitly; the row is granted to the
 * tenant_admin role too so it shows in the role editor.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        if (! DB::table('permissions')->where('name', 'dashboard.owner')->where('guard_name', 'web')->exists()) {
            DB::table('permissions')->insert(['name' => 'dashboard.owner', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        }

        $permissionId = DB::table('permissions')->where('name', 'dashboard.owner')->where('guard_name', 'web')->value('id');
        foreach (DB::table('roles')->where('name', 'tenant_admin')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }

        Cache::forget(config('permission.cache.key', 'spatie.permission.cache'));
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'dashboard.owner')->where('guard_name', 'web')->delete();
        Cache::forget(config('permission.cache.key', 'spatie.permission.cache'));
    }
};
