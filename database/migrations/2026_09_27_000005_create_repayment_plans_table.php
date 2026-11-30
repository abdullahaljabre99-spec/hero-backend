<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §33. CRITICAL RULE: once repayment has started, direct
 * modification of amount/installment_count/installment_amount/first
 * installment date is blocked (enforced in
 * App\Application\Actions\FinancialRequest\AdjustRepaymentPlanAction and
 * the absence of any generic update endpoint) — changes go through
 * repayment_plan_adjustments (ADR-33).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repayment_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('financial_request_id');
            $table->unsignedBigInteger('liability_id');

            $table->date('first_installment_date');
            $table->unsignedInteger('installment_count');
            $table->decimal('installment_amount', 14, 2);
            $table->string('currency');

            $table->string('status')->default('active'); // active|completed|cancelled

            $table->timestamp('started_at');

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')->cascadeOnDelete();
            $table->foreign(['financial_request_id', 'company_id'])
                ->references(['id', 'company_id'])->on('financial_requests')->cascadeOnDelete();
            $table->foreign(['liability_id', 'company_id'])
                ->references(['id', 'company_id'])->on('liabilities')->cascadeOnDelete();

            $table->unique(['id', 'company_id']);
            $table->unique(['financial_request_id']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repayment_plans');
    }
};
