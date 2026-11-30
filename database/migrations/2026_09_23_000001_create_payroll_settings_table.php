<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/WORKFLOWS.md §21 "Warnings... Whether each warning blocks approval
 * depends on company configuration." docs/CLAUDE.md "Payroll Warnings"
 * section lists the warning categories; blocking behavior is explicitly
 * company-configurable, never hard-coded (ADR-7/12 pattern — its own
 * normalized domain-config table, one row per company, mirroring
 * overtime_rules).
 *
 * `standard_month_days` is the divisor used to derive a daily salary rate
 * for absence/unpaid-leave deductions (see docs/DECISIONS.md ADR-24) —
 * a necessary, company-configurable input, not a fabricated business
 * rule, since no fixed divisor is specified anywhere in the source docs
 * and one is unavoidable for any day-based deduction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();

            $table->unsignedInteger('standard_month_days')->default(30);
            $table->decimal('standard_hours_per_day', 4, 2)->unsigned()->default(8);

            // No overtime pay premium/multiplier is documented anywhere
            // in the source materials (see docs/DECISIONS.md ADR-24
            // addendum). Defaults to 1.0 (paid at the plain equivalent
            // hourly rate, no invented premium) and must be reviewed and
            // configured by each company — e.g. per local labor law —
            // before being relied on for real pay.
            $table->decimal('overtime_rate_multiplier', 5, 2)->unsigned()->default(1.00);

            $table->unsignedInteger('abnormal_salary_variance_percent')->default(30);

            $table->boolean('block_on_missing_salary')->default(true);
            $table->boolean('block_on_missing_attendance')->default(false);
            $table->boolean('block_on_abnormal_salary')->default(false);
            $table->boolean('block_on_unapproved_overtime')->default(false);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_settings');
    }
};
