<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/DATABASE.md §16, docs/WORKFLOWS.md §10. Correction types per
     * the spec: Add In, Add Out, Edit In, Edit Out, Delete Duplicate,
     * Edit Day Result, Correct Shift.
     *
     * "The correction must reference the original data but never
     * overwrite it" — target_movement_id references
     * attendance_raw_movements (nullable: "Correct Shift" and some
     * "Edit Day Result" cases correct the day, not a specific movement),
     * and applying an approved correction NEVER updates or deletes that
     * raw movement row; it creates a NEW raw movement (source =
     * "correction") and/or triggers recalculation of the affected
     * attendance_daily_results row. See ApplyAttendanceCorrectionAction.
     *
     * Status vocabulary uses the standard HERO set (docs/WORKFLOWS.md
     * §2): draft/submitted/approved/rejected/returned/cancelled/applied.
     * This phase implements direct status transitions under permission
     * rather than creating real WorkflowInstance/WorkflowDefinition rows
     * — see PHASE6_IMPLEMENTATION_REPORT.md for why, matching the same
     * evidence-driven decision already made for ApproverResolver in
     * Phase 5.
     */
    public function up(): void
    {
        Schema::create('attendance_correction_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->string('correction_type');

            $table->unsignedBigInteger('target_movement_id')->nullable();
            $table->timestamp('new_time')->nullable();

            $table->text('reason');
            $table->string('attachment_path')->nullable();
            $table->text('notes')->nullable();

            $table->string('status')->default('submitted');

            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['target_movement_id', 'company_id'], 'acr_target_movement_fk')
                ->references(['id', 'company_id'])->on('attendance_raw_movements')
                ->restrictOnDelete();

            $table->foreign('requested_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('decided_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['company_id', 'employee_id', 'date']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_correction_requests');
    }
};
