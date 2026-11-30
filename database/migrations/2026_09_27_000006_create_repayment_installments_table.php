<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §33. `payroll_period_id`/`payroll_line_id` are the
 * "payroll source" reference: nullable until a payroll period is closed
 * with a matching deduction line (ADR-34 payroll integration). Keeps the
 * full traceability chain: financial_requests -> liabilities ->
 * repayment_plans -> repayment_installments -> payroll_lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repayment_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('repayment_plan_id');

            $table->unsignedInteger('sequence');
            $table->date('due_date');
            $table->decimal('expected_amount', 14, 2);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->string('currency');

            $table->unsignedBigInteger('payroll_period_id')->nullable();
            $table->unsignedBigInteger('payroll_line_id')->nullable();

            $table->string('status')->default('pending'); // pending|paid|partially_paid|overdue|cancelled
            $table->timestamp('paid_at')->nullable();

            $table->timestamps();

            $table->foreign(['repayment_plan_id', 'company_id'])
                ->references(['id', 'company_id'])->on('repayment_plans')->cascadeOnDelete();
            $table->foreign(['payroll_period_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_periods')->restrictOnDelete();

            $table->unique(['repayment_plan_id', 'sequence']);
            $table->index(['company_id', 'status']);
            $table->index(['payroll_period_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repayment_installments');
    }
};
