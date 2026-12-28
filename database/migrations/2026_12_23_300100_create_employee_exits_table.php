<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exit & full-and-final settlement, managed from the employee screen.
 * One row per exit; the settlement worksheet (lines, edits, working) is a
 * JSON snapshot on the row. Money is paid as payroll adjustments in the
 * final payroll month, so payslip / bank file / audit are the normal ones.
 *
 * Also: leave types get an optional cap on days encashed at exit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_exits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // resignation, termination, retirement, absconding, death
            $table->date('resignation_date');
            $table->date('last_working_day');
            $table->text('reason')->nullable();
            $table->unsignedSmallInteger('notice_period_days')->default(0);
            $table->string('notice_action', 10)->default('waive'); // waive, recover, pay
            $table->unsignedTinyInteger('encashment_divisor')->default(26);
            // initiated, draft, pending (approval), approved, rejected, closed, cancelled
            $table->string('status', 20)->default('initiated');
            $table->json('settlement')->nullable();
            $table->decimal('net_settlement', 12, 2)->default(0);
            $table->decimal('recoverable_amount', 12, 2)->default(0);
            $table->foreignId('payroll_run_id')->nullable()->constrained('payroll_runs')->nullOnDelete();
            $table->date('previous_date_of_leaving')->nullable();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('login_disabled_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_via', 20)->nullable(); // payroll, manual
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
            $table->index(['company_id', 'status', 'last_working_day']);
        });

        if (! Schema::hasColumn('leave_types', 'max_encash_days')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->decimal('max_encash_days', 6, 2)->nullable()->after('encashable');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_exits');
        if (Schema::hasColumn('leave_types', 'max_encash_days')) {
            Schema::table('leave_types', fn (Blueprint $table) => $table->dropColumn('max_encash_days'));
        }
    }
};
