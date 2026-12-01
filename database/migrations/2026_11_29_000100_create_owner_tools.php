<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tools for small-business owners:
 *  - salary advance requests (employee asks, owner approves → an advance recovered by payroll);
 *  - shop punch devices (a shared phone / tablet at the counter, paired once with a code);
 *  - a punch PIN per employee for those devices;
 *  - one daily attendance summary per organisation per day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_advance_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unsignedTinyInteger('recover_months')->default(1);
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('employee_loan_id')->nullable()->constrained('employee_loans')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'status']);
            $table->index(['employee_id', 'status']);
        });

        Schema::create('kiosk_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('pairing_code', 12)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('kiosk_pin')->nullable()->after('geofence_mode');
            $table->unsignedTinyInteger('kiosk_pin_failures')->default(0)->after('kiosk_pin');
            $table->timestamp('kiosk_locked_until')->nullable()->after('kiosk_pin_failures');
        });

        Schema::create('attendance_digests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_digests');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['kiosk_pin', 'kiosk_pin_failures', 'kiosk_locked_until']);
        });
        Schema::dropIfExists('kiosk_devices');
        Schema::dropIfExists('salary_advance_requests');
    }
};
