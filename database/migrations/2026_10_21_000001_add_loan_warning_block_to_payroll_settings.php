<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec §37: payroll approval warnings include "loan without repayment plan",
 * and whether a warning blocks approval is a company setting. Defaults to
 * false (warning only), matching the other optional blocking toggles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_settings', function (Blueprint $table) {
            $table->boolean('block_on_loan_without_repayment_plan')->default(false)->after('block_on_unapproved_overtime');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_settings', function (Blueprint $table) {
            $table->dropColumn('block_on_loan_without_repayment_plan');
        });
    }
};
