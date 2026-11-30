<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §22 "Leave requests / leave_requests".
 *
 * Workflow-bearing table -> no soft delete (ADR-6 / DATABASE.md §44 explicitly
 * names leave_requests in the "must not soft-delete" list). Lifecycle is
 * explicit status values instead: pending, approved, rejected, cancelled.
 *
 * Approval flow: docs/WORKFLOWS.md §6-7 describe workflow_instance_steps as the
 * canonical generic-engine mechanism, but the WorkflowInstanceStep model/migration
 * source was not supplied in this chat's evidence (same genuine gap already
 * documented in Phase 5 §8 and Phase 6 §3 for AttendanceCorrectionRequest). This
 * table therefore uses the identical, already-established pattern: direct status
 * transitions plus an explicit approver_user_id/decided_by/decided_at audit trail,
 * rather than fabricating WorkflowInstanceStep linkage. See PHASE_7_IMPLEMENTATION_REPORT.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id');

            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('half_day_start')->default(false);
            $table->boolean('half_day_end')->default(false);
            $table->decimal('number_of_days', 6, 2);

            // Balance snapshot at submission time (audit / transparency, WORKFLOWS.md §27).
            $table->decimal('balance_before', 6, 2)->nullable();
            $table->decimal('balance_after_projected', 6, 2)->nullable();

            $table->text('reason')->nullable();
            $table->string('attachment_path')->nullable();
            $table->text('notes')->nullable();

            $table->string('status')->default('pending');
            // pending | approved | rejected | cancelled

            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->timestamp('submitted_at')->nullable();

            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable(); // required on reject, WORKFLOWS.md §8

            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();

            // Set once the approved leave's effect has been applied to Attendance,
            // and cleared/re-set on reversal — see LeaveAttendanceIntegrationService.
            $table->boolean('attendance_effect_applied')->default(false);
            $table->timestamp('attendance_effect_applied_at')->nullable();

            // Optional reference to whichever workflow_definitions/workflow_instances
            // row was used, kept nullable so this table works whether or not the
            // generic engine is actually wired in for this operation (see class docblock).
            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['leave_type_id', 'company_id'])
                ->references(['id', 'company_id'])->on('leave_types')
                ->restrictOnDelete();

            $table->index(['company_id', 'employee_id', 'status']);
            $table->index(['company_id', 'start_date', 'end_date']);
            // Composite-FK support for any future child table referencing a request.
            $table->unique(['id', 'company_id'], 'leave_requests_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
    }
};
