<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** First-deduction month an earlier approver (HR) picked, so the final approval keeps it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_advance_requests', function (Blueprint $table) {
            $table->unsignedTinyInteger('start_month')->nullable()->after('recover_months');
            $table->unsignedSmallInteger('start_year')->nullable()->after('start_month');
        });
    }

    public function down(): void
    {
        Schema::table('salary_advance_requests', function (Blueprint $table) {
            $table->dropColumn(['start_month', 'start_year']);
        });
    }
};
