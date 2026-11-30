<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/CLAUDE.md §20/§55 "Overtime rules" is explicitly listed as
 * company-configurable business policy, not hard-coded PHP conditions
 * (ADR-7/12 pattern: domain policy lives in its own normalized
 * configuration table, never a catch-all JSON settings blob).
 *
 * One row per company (singleton), matching the company_settings
 * migration's exact shape/precedent. Only the numeric/rounding shape of
 * the rule is stored here — pay-rate/multiplier fields belong to Payroll
 * (Phase 9, out of scope) since Phase 8 produces approved HOURS, not
 * currency amounts (docs/CLAUDE.md §20 "Overtime is NOT automatically
 * payable"; Phase 8 boundary explicitly excludes Payroll).
 *
 * Reference/configuration table -> soft-deletable is not applicable here
 * (singleton row, deactivation has no meaning distinct from simply not
 * existing yet); no soft delete (ADR-6 default when in doubt).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();

            // Below this many minutes of actual excess time, an overtime
            // result is not eligible for hours approval at all
            // (docs/DATABASE.md §23 "minimum overtime" calculation input).
            $table->unsignedInteger('minimum_overtime_minutes')->default(30);

            // Per-assignment / per-day / per-month caps ("maximum overtime",
            // same source). All nullable = no cap enforced for that
            // dimension, left to human hours-approval judgment.
            $table->unsignedInteger('maximum_overtime_minutes_per_assignment')->nullable();
            $table->unsignedInteger('maximum_overtime_minutes_per_day')->nullable();
            $table->unsignedInteger('maximum_overtime_minutes_per_month')->nullable();

            // Rounding applied to actual_minutes when producing the
            // suggested approved_minutes value (never silently applied to
            // the raw actual_minutes evidence itself).
            $table->unsignedInteger('rounding_increment_minutes')->default(1);
            $table->string('rounding_method')->default('nearest'); // nearest | up | down

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_rules');
    }
};
