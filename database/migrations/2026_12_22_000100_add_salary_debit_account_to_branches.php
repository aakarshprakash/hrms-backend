<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The company account a branch pays salaries from: printed as Debit_Ac on the
 * bank transfer sheet and the request letter handed to the bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('salary_debit_account', 34)->nullable()->after('payroll_days_in_month');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('salary_debit_account');
        });
    }
};
