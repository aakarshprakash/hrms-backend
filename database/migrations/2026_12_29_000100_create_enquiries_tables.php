<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer enquiries, owned by an employee so that they can be handed to a
 * colleague when the owner is absent. The module joins the paid plans and the
 * founding plan, but stays off until an organisation switches it on.
 */
return new class extends Migration
{
    private const PLANS = ['starter', 'growth', 'enterprise', 'legacy'];

    private const ROLES = ['branch_admin', 'manager'];

    public function up(): void
    {
        Schema::create('enquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('covering_for')->nullable()->constrained('employees')->nullOnDelete(); // whose it is, while a colleague covers
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('customer_name', 191);
            $table->string('phone', 20);                                 // E.164
            $table->string('source', 20);
            $table->string('campaign', 120)->nullable();
            $table->text('requirement');
            $table->string('status', 12)->default('new');                // new | follow_up | won | lost
            $table->date('next_follow_up_on')->nullable();
            $table->date('reminded_on')->nullable();
            $table->string('lost_reason', 191)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['assigned_to', 'status']);
            $table->index(['company_id', 'phone']);
        });

        Schema::create('enquiry_deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('enquiry_id')->constrained('enquiries')->cascadeOnDelete();
            $table->string('title', 191);
            $table->decimal('value', 14, 2)->default(0);
            $table->string('stage', 12)->default('new');
            $table->date('expected_close_on')->nullable();
            $table->string('lost_reason', 191)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'stage']);
        });

        Schema::create('enquiry_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('enquiry_id')->constrained('enquiries')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 12);                                  // created | updated | note | transferred
            $table->text('body');
            $table->timestamps();
        });

        foreach (Plan::whereIn('code', self::PLANS)->get() as $plan) {
            $plan->update(['features' => array_values(array_unique([...(array) $plan->features, 'enquiries']))]);
        }

        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'enquiries.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permissionId = DB::table('permissions')->where('name', 'enquiries.manage')->where('guard_name', 'web')->value('id');
        foreach (DB::table('roles')->whereIn('name', self::ROLES)->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }
        Cache::forget(config('permission.cache.key', 'spatie.permission.cache'));
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_deals');
        Schema::dropIfExists('enquiry_events');
        Schema::dropIfExists('enquiries');

        foreach (Plan::whereIn('code', self::PLANS)->get() as $plan) {
            $plan->update(['features' => array_values(array_diff((array) $plan->features, ['enquiries']))]);
        }

        $ids = DB::table('permissions')->where('name', 'enquiries.manage')->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        Cache::forget(config('permission.cache.key', 'spatie.permission.cache'));
    }
};
