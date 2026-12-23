<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A Business is a legal entity inside one tenant (a client group can run
 * several companies, each with its own PAN, TAN, PF/ESI codes, PT
 * registration and salary account). Branches belong to a business.
 *
 * Backfill: every company gets one business carrying its current statutory
 * identity, and all its branches join it -- single-business clients behave
 * exactly as before. Company-level fields stay as the fallback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 191);
            $table->string('legal_name', 191)->nullable();
            $table->string('pan', 10)->nullable();
            $table->string('tan', 10)->nullable();
            $table->string('pf_establishment_code', 30)->nullable();
            $table->string('esi_employer_code', 30)->nullable();
            $table->string('pt_registration', 40)->nullable();
            $table->string('gstin', 20)->nullable();
            $table->string('address_line1', 255)->nullable();
            $table->string('address_line2', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('salary_debit_account', 20)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_ifsc', 11)->nullable();
            $table->string('logo_path', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable()->after('company_id')->constrained('businesses')->nullOnDelete();
        });

        $this->backfill();
    }

    /** One business per company from its current identity; its branches join it. Idempotent (public for tests). */
    public function backfill(): void
    {
        $now = now();
        $done = DB::table('businesses')->distinct()->pluck('company_id')->all();
        foreach (DB::table('companies')->whereNotIn('id', $done)->orderBy('id')->get() as $company) {
            $statutory = json_decode($company->statutory ?? 'null', true) ?: [];

            $businessId = DB::table('businesses')->insertGetId([
                'company_id' => $company->id,
                'name' => $company->name,
                'legal_name' => $company->legal_name ?? null,
                'pan' => $statutory['pan'] ?? null,
                'tan' => $statutory['tan'] ?? null,
                'pf_establishment_code' => $statutory['pf_establishment_code'] ?? null,
                'esi_employer_code' => $statutory['esi_employer_code'] ?? null,
                'pt_registration' => $statutory['pt_registration'] ?? null,
                'gstin' => $statutory['gstin'] ?? null,
                'address_line1' => $company->address_line1 ?? null,
                'address_line2' => $company->address_line2 ?? null,
                'city' => $company->city ?? null,
                'state' => $company->state ?? null,
                'postal_code' => $company->postal_code ?? null,
                'logo_path' => $company->logo_path ?? null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('branches')->where('company_id', $company->id)->update(['business_id' => $businessId]);
        }
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
        });
        Schema::dropIfExists('businesses');
    }
};
