<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §26 "payroll_runs / payroll_employee_records" — "a
 * child record per employee per payroll period." Workflow/financial
 * record -> no soft delete (ADR-6). All monetary columns are `decimal`,
 * never float/double (docs/CLAUDE.md §47).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_employee_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('payroll_period_id');
            $table->unsignedBigInteger('employee_id');

            $table->string('currency'); // the period's currency; every amount below is in this currency

            $table->decimal('base_salary_amount', 14, 2)->default(0);
            $table->decimal('allowances_total', 14, 2)->default(0);
            $table->decimal('overtime_total', 14, 2)->default(0);
            $table->decimal('incentives_total', 14, 2)->default(0);
            $table->decimal('commissions_total', 14, 2)->default(0);
            $table->decimal('other_additions_total', 14, 2)->default(0);
            $table->decimal('deductions_total', 14, 2)->default(0);
            // advances/loans: docs/DATABASE.md §26 lists these as
            // conceptual fields; no Advances/Loans domain exists yet
            // (Phase 11). Columns are kept, always 0 in this phase — see
            // docs/DECISIONS.md ADR-27 — never fabricated.
            $table->decimal('advances_total', 14, 2)->default(0);
            $table->decimal('loans_total', 14, 2)->default(0);

            $table->decimal('gross_amount', 14, 2)->default(0);
            $table->decimal('net_amount', 14, 2)->default(0);

            $table->unsignedInteger('calculation_version')->default(0);
            $table->string('status')->default('pending'); // pending | calculated | approved
            $table->timestamp('calculated_at')->nullable();

            $table->timestamps();

            $table->foreign(['payroll_period_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_periods')
                ->cascadeOnDelete();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->unique(['payroll_period_id', 'employee_id'], 'payroll_employee_records_period_employee_unique');
            $table->index(['company_id', 'employee_id']);
            $table->unique(['id', 'company_id'], 'payroll_employee_records_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_employee_records');
    }
};
