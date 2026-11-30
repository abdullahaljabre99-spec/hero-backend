<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_settings', function (Blueprint $table) {
            $table->string('late_deduction_method')->default('none');
            $table->decimal('late_deduction_rate_multiplier', 5, 2)->unsigned()->default(1);
            $table->string('absence_deduction_method')->default('daily');
            $table->decimal('absence_deduction_rate_multiplier', 5, 2)->unsigned()->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('payroll_settings', function (Blueprint $table) {
            $table->dropColumn([
                'late_deduction_method',
                'late_deduction_rate_multiplier',
                'absence_deduction_method',
                'absence_deduction_rate_multiplier',
            ]);
        });
    }
};
