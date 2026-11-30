<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company-defined list of entitlement codes that a person must EXPLICITLY decide on before a final
 * settlement can be reviewed or approved. NULL = the system default list (config termination_settlement);
 * [] = the company has explicitly declared that none apply. No amount or legal rule is stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('termination_settings', function (Blueprint $table) {
            $table->json('required_entitlements')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('termination_settings', function (Blueprint $table) {
            $table->dropColumn('required_entitlements');
        });
    }
};
