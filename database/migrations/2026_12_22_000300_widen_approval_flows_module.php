<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Approval flows now also cover salary advances and incentives; the module list lives in ApprovalFlowController::MODULES. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_flows', function (Blueprint $table) {
            $table->string('module', 30)->change();
        });
    }

    public function down(): void
    {
        // Left as a string on purpose: restoring the enum would mean deleting the advance,
        // incentive and exit flows, and their approval history cascades with them.
    }
};
