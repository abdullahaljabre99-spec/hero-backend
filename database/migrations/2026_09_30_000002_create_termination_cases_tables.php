<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 (ADR-39/40). A termination case is a historical business record:
 * never deleted, never overwritten. Closing, cancelling or rejecting only
 * move `status`; every step is also appended to the immutable
 * `termination_case_events` history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('termination_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('termination_reason_id');

            $table->string('status')->default('draft');
            $table->date('request_date')->nullable();
            $table->date('effective_date');
            $table->text('notes')->nullable();

            // Nullable by design (ADR-35 precedent): no ApproverResolver exists yet.
            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            // Snapshots taken at initiation so later changes never rewrite them.
            $table->string('employee_status_at_initiation')->nullable();
            $table->unsignedBigInteger('manager_employee_id')->nullable();

            // At most ONE open case per employee, enforced by the database:
            // set to employee_id while open, NULL once terminal (NULLs never collide).
            $table->unsignedBigInteger('open_employee_key')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('rejected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('final_employee_status')->nullable();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->unique(['company_id', 'open_employee_key'], 'termination_cases_one_open_per_employee');
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'employee_id']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->restrictOnDelete();
            $table->foreign(['termination_reason_id', 'company_id'], 'tc_reason_fk')
                ->references(['id', 'company_id'])->on('termination_reasons')
                ->restrictOnDelete();
        });

        Schema::create('clearance_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('termination_case_id');
            $table->unsignedBigInteger('clearance_item_definition_id')->nullable();

            // Snapshots: later edits of the definition never rewrite a case's checklist.
            $table->string('name');
            $table->string('category')->nullable();
            $table->boolean('is_required')->default(false);
            $table->unsignedBigInteger('required_document_type_id')->nullable();

            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending'); // pending|cleared|waived|not_applicable|deducted
            $table->text('notes')->nullable();
            $table->date('resolved_on')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();

            // Money/asset obligation settled through the final settlement.
            $table->decimal('deduction_amount', 14, 2)->nullable();
            $table->string('deduction_currency', 3)->nullable();

            // Supporting records.
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->string('supporting_reference')->nullable();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'termination_case_id', 'status']);

            $table->foreign(['termination_case_id', 'company_id'], 'ci_case_fk')
                ->references(['id', 'company_id'])->on('termination_cases')
                ->restrictOnDelete();
            $table->foreign(['clearance_item_definition_id', 'company_id'], 'ci_definition_fk')
                ->references(['id', 'company_id'])->on('clearance_item_definitions')
                ->restrictOnDelete();
        });

        Schema::create('termination_open_request_conflicts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('termination_case_id');
            $table->string('request_type');
            $table->unsignedBigInteger('request_id');
            $table->string('status_at_detection');
            $table->timestamp('detected_at');

            $table->string('status')->default('open'); // open|resolved
            $table->string('resolution')->nullable(); // acknowledged|resolved_externally
            $table->text('resolution_notes')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['termination_case_id', 'request_type', 'request_id'], 'toc_case_request_unique');
            $table->unique(['id', 'company_id']);
            $table->foreign(['termination_case_id', 'company_id'], 'toc_case_fk')
                ->references(['id', 'company_id'])->on('termination_cases')
                ->restrictOnDelete();
        });

        // Append-only history (no updated_at, models refuse update/delete).
        Schema::create('termination_case_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('termination_case_id');
            $table->string('event_type');
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('previous_manager_employee_id')->nullable();
            $table->unsignedBigInteger('new_manager_employee_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'termination_case_id', 'id'], 'tce_case_idx');
            $table->foreign(['termination_case_id', 'company_id'], 'tce_case_fk')
                ->references(['id', 'company_id'])->on('termination_cases')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('termination_case_events');
        Schema::dropIfExists('termination_open_request_conflicts');
        Schema::dropIfExists('clearance_items');
        Schema::dropIfExists('termination_cases');
    }
};
