<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->date('position_effective_date')->nullable()->after('effective_date');
            $table->date('salary_effective_date')->nullable()->after('position_effective_date');
        });
    }

    public function down(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn(['position_effective_date', 'salary_effective_date']);
        });
    }
};
