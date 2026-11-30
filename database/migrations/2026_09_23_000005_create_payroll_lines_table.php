<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §27 "payroll_lines" — "record each material
 * component... so the payslip and audit layer can explain the final
 * number." Workflow/financial record -> no soft delete (ADR-6).
 *
 * `source_type` is a plain string, not a DB enum, deliberately: it must
 * stay open to values this phase does not yet produce (e.g. a future
 * `retroactive_adjustment` or `loan_repayment` from Phase 10/11) without
 * a schema migration — see docs/DECISIONS.md ADR-27. This phase only
 * ever writes: base_salary, payroll_component, attendance_absence,
 * leave_deduction, overtime, manual_adjustment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('payroll_employee_record_id');

            $table->string('source_type');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('payroll_component_id')->nullable();

            $table->string('description');
            $table->string('direction'); // addition | deduction

            // Amount as originally sourced, in `currency` below.
            $table->decimal('amount', 14, 2);
            $table->string('currency');

            // Amount actually applied to the employee record, in the
            // period's currency (docs/DATABASE.md §27 "exchange rate/
            // reference used if applicable"; §30 "preserve ... rate
            // actually used").
            $table->decimal('amount_in_period_currency', 14, 2);
            $table->decimal('exchange_rate', 18, 6)->nullable();
            $table->string('exchange_rate_source')->nullable(); // e.g. "exchange_rates#12" or "manual"

            // Narrow, non-authoritative explanatory detail only (e.g.
            // {"late_minutes":30}) — never the source of truth for the
            // amount/direction/source_type columns above. Same JSON
            // carve-out already used for workflow condition sets
            // (docs/DECISIONS.md ADR-16).
            $table->json('calculation_metadata')->nullable();

            $table->timestamps();

            $table->foreign(['payroll_employee_record_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_employee_records')
                ->cascadeOnDelete();

            $table->foreign(['payroll_component_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_components')
                ->restrictOnDelete();

            $table->index(['company_id', 'payroll_employee_record_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_lines');
    }
};
