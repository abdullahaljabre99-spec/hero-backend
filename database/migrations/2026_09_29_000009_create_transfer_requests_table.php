<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/WORKFLOWS.md §15 (Phase 12): the approval-gated, effective-dated
 * transfer request. `new_*` NULL means "unchanged"; `previous_*` is the
 * snapshot taken at request time and is used to detect a conflicting
 * organizational change before execution (CLAUDE.md §42). Execution
 * delegates to the existing TransferEmployeeAction so the Phase 5
 * organization history remains the single history mechanism.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfer_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            foreach (['branch', 'department', 'section', 'job', 'manager'] as $dimension) {
                $table->unsignedBigInteger("previous_{$dimension}_id")->nullable();
                $table->unsignedBigInteger("new_{$dimension}_id")->nullable();
            }

            $table->date('effective_date');
            $table->text('reason');

            $table->string('status')->default('draft');
            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('executed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('executed_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            foreach (['branch' => 'branches', 'department' => 'departments', 'section' => 'sections', 'job' => 'job_titles'] as $dimension => $tableName) {
                $table->foreign(["previous_{$dimension}_id", 'company_id'])
                    ->references(['id', 'company_id'])->on($tableName)->restrictOnDelete();
                $table->foreign(["new_{$dimension}_id", 'company_id'])
                    ->references(['id', 'company_id'])->on($tableName)->restrictOnDelete();
            }

            $table->foreign(['previous_manager_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')->restrictOnDelete();
            $table->foreign(['new_manager_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_requests');
    }
};
