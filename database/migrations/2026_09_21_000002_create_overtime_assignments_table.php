<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §23 "overtime_assignments"; docs/WORKFLOWS.md §11 main
 * flow: Manager Creates Assignment -> HR Reviews -> HR Approves/Rejects/
 * Returns -> Employee Performs Work -> ... (docs/CLAUDE.md §20).
 *
 * Workflow-bearing table -> no soft delete (ADR-6 / DATABASE.md §44 names
 * overtime_assignments explicitly in the "must not soft-delete" list).
 * Lifecycle is explicit status values, matching the identical,
 * already-established pattern used by leave_requests
 * (2026_09_20_000004_create_leave_requests_table.php): the
 * WorkflowInstanceStep chain requires live approver resolution against
 * organizational/manager data, and ApproverResolver is still bound to
 * NullApproverResolver in AppServiceProvider (no later phase has replaced
 * it) — so this table uses direct status transitions plus an explicit
 * assigned_by/decided_by/decided_at audit trail instead of fabricating
 * WorkflowInstanceStep linkage. See PHASE_8_IMPLEMENTATION_REPORT.md and
 * docs/DECISIONS.md ADR-19 (identical reasoning to ADR to Phase 7's leave
 * approach, extended here).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');

            $table->date('date');
            $table->string('task')->nullable();
            $table->text('reason')->nullable();
            $table->time('start_time');
            $table->time('end_time');

            // Manager-expected duration in minutes, derived from
            // start_time/end_time at creation (docs/DATABASE.md §23
            // "expected_hours" — stored in minutes for the same precision
            // reason overtime_results uses minutes throughout).
            $table->unsignedInteger('expected_minutes');

            $table->text('notes')->nullable();
            $table->string('attachment_path')->nullable();

            $table->string('status')->default('pending_hr');
            // draft | pending_hr | approved | rejected | returned | cancelled

            // The manager who created/assigned this overtime
            // (docs/DATABASE.md §23 "manager reference").
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->timestamp('submitted_at')->nullable();

            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable(); // required on reject/return

            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();

            // Optional reference to whichever workflow_definitions/
            // workflow_instances row was used, kept nullable so this table
            // works whether or not the generic engine is actually wired in
            // for this operation (see class docblock) — identical pattern
            // to leave_requests.workflow_instance_id.
            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->index(['company_id', 'employee_id', 'status']);
            $table->index(['company_id', 'date']);
            // Composite-FK support for overtime_results.
            $table->unique(['id', 'company_id'], 'overtime_assignments_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_assignments');
    }
};
