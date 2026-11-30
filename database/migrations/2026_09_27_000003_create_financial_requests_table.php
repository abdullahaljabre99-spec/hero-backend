<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §32 / docs/CLAUDE.md §26. Status is a closed lifecycle
 * enum (App\Domain\FinancialRequest\Enums\FinancialRequestStatus) — unlike
 * financial_request_types.code, this vocabulary IS fixed by the
 * documented workflow. `workflow_instance_id` is kept nullable for future
 * wiring exactly as overtime_assignments/leave_requests already do
 * (ADR-19/ADR-32): review/approval are direct status transitions here,
 * not driven through WorkflowInstance, because NullApproverResolver is
 * still unresolved (no phase has supplied real approver-resolution data).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('financial_request_type_id');

            $table->decimal('amount', 14, 2);
            $table->string('currency');
            $table->text('reason');
            $table->date('request_date');

            $table->unsignedInteger('installments_count');
            $table->decimal('installment_amount', 14, 2);
            $table->date('first_installment_date');

            $table->string('attachment_path')->nullable();
            $table->text('notes')->nullable();

            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            $table->string('status')->default('draft');

            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->unsignedBigInteger('disbursed_by_user_id')->nullable();
            $table->timestamp('disbursed_at')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')->cascadeOnDelete();
            $table->foreign(['financial_request_type_id', 'company_id'])
                ->references(['id', 'company_id'])->on('financial_request_types')->cascadeOnDelete();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_requests');
    }
};
