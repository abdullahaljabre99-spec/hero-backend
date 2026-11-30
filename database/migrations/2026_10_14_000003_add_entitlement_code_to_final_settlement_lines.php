<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('final_settlement_lines', function (Blueprint $table) {
            $table->string('entitlement_code', 60)->nullable()->after('is_manual');
        });
    }

    public function down(): void
    {
        Schema::table('final_settlement_lines', function (Blueprint $table) {
            $table->dropColumn('entitlement_code');
        });
    }
};
