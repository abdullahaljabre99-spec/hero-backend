<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/WORKFLOWS.md §21 "Warnings" / docs/CLAUDE.md "Payroll Warnings":
 * detected conditions must be visible and explicit, and whether each
 * blocks approval is company-configurable (payroll_settings). Stored as
 * real rows rather than a JSON blob on payroll_employee_records, per
 * docs/CLAUDE.md §46 ("avoid storing critical business data only inside
 * JSON fields") — a warning is itself an auditable business fact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('payroll_employee_record_id');

            $table->string('type');
            // employee_without_salary | employee_without_attendance |
            // abnormal_salary_variance | unapproved_overtime_pending

            $table->text('message');
            $table->boolean('blocks_approval')->default(false);
            $table->boolean('resolved')->default(false);

            $table->timestamps();

            $table->foreign(['payroll_employee_record_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_employee_records')
                ->cascadeOnDelete();

            $table->index(['company_id', 'payroll_employee_record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_warnings');
    }
};
