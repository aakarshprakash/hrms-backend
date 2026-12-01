<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll groups: employees of a branch split into groups (e.g. Office staff, Workshop,
 * Drivers) that are paid in their own payroll runs. A run now has a scope:
 *   all        -- everyone in the branch (as before; the only kind before groups)
 *   group      -- one payroll group
 *   ungrouped  -- everyone in the branch who is in no group
 * `scope_key` ("all", "ungrouped", "g12") keeps one run per branch, month and scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->string('color', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('payroll_group_id')->nullable()->after('work_location_id')->constrained('payroll_groups')->nullOnDelete();
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->foreignId('payroll_group_id')->nullable()->after('branch_id')->constrained('payroll_groups')->restrictOnDelete();
            $table->string('scope', 12)->default('all')->after('payroll_group_id');
            $table->string('scope_key', 20)->default('all')->after('scope');
        });

        // The new unique index starts with branch_id too, so the branch foreign key keeps an index
        // while the old one is dropped.
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->unique(['branch_id', 'month', 'year', 'scope_key'], 'payroll_runs_branch_period_scope_unique');
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropUnique(['branch_id', 'month', 'year']);
        });
    }

    public function down(): void
    {
        // Only whole-branch runs fit the old one-run-per-month rule.
        DB::table('payroll_runs')->where('scope', '!=', 'all')->delete();
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->unique(['branch_id', 'month', 'year']);
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropUnique('payroll_runs_branch_period_scope_unique');
            $table->dropConstrainedForeignId('payroll_group_id');
            $table->dropColumn(['scope', 'scope_key']);
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payroll_group_id');
        });
        Schema::dropIfExists('payroll_groups');
    }
};
