<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §10 (Phase 12): the ORIGINATING operation of a salary
 * change (single or bulk). Per-employee effects live in `salary_changes`.
 * Status is the closed lifecycle draft -> submitted -> approved ->
 * executed (+ rejected/cancelled); direct status transitions, with
 * `workflow_instance_id` kept nullable for future wiring (ADR-19/32/35).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('change_type');                 // percentage | absolute
            $table->decimal('percentage', 8, 4)->nullable();
            $table->string('target_scope')->default('employees'); // employees | department | all_eligible
            $table->unsignedBigInteger('target_department_id')->nullable();

            $table->text('reason');
            $table->date('effective_date');
            $table->string('attachment_path')->nullable();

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
            $table->index(['company_id', 'status']);

            $table->foreign(['target_department_id', 'company_id'])
                ->references(['id', 'company_id'])->on('departments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_change_requests');
    }
};
