<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('overtime_rules', function (Blueprint $table) {
            $table->decimal('normal_calculation_rate', 5, 2)->unsigned()->default(1.00)->after('rounding_method');
            $table->decimal('holiday_calculation_rate', 5, 2)->unsigned()->default(1.50)->after('normal_calculation_rate');
            $table->decimal('night_calculation_rate', 5, 2)->unsigned()->default(1.25)->after('holiday_calculation_rate');
        });
    }

    public function down(): void
    {
        Schema::table('overtime_rules', function (Blueprint $table) {
            $table->dropColumn([
                'normal_calculation_rate',
                'holiday_calculation_rate',
                'night_calculation_rate',
            ]);
        });
    }
};
