<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_request_settings', function (Blueprint $table) {
            $table->char('currency', 3)->nullable()->after('maximum_amount');
        });
    }

    public function down(): void
    {
        Schema::table('financial_request_settings', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
