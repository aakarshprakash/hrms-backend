<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional limit: requests above this amount (e.g. salary advances) also need the Owner. Null = off. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_flows', function (Blueprint $table) {
            $table->decimal('owner_above_amount', 12, 2)->nullable()->after('steps_json');
        });
    }

    public function down(): void
    {
        Schema::table('approval_flows', function (Blueprint $table) {
            $table->dropColumn('owner_above_amount');
        });
    }
};
