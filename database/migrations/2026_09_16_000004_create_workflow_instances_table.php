<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * subject_type/subject_id: polymorphic reference to whatever business
     * record this workflow governs (a future LeaveRequest, OvertimeAssignment,
     * etc.). The engine is generic — it must not know what subject types
     * exist (see prompt §17), so a polymorphic pair is the minimal-invasive
     * way to let any future module attach to this engine without the engine
     * depending on them.
     *
     * workflow_definition_id / workflow_condition_set_id are kept for
     * reference/audit only — the actual steps executed are the immutable
     * snapshot in workflow_instance_steps, never re-derived from these.
     */
    public function up(): void
    {
        Schema::create('workflow_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('workflow_definition_id')->constrained('workflow_definitions')->restrictOnDelete();
            $table->foreignId('workflow_condition_set_id')->constrained('workflow_condition_sets')->restrictOnDelete();

            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');

            $table->string('operation_type');
            $table->string('status')->default('draft');
            $table->unsignedInteger('current_step_order')->nullable();

            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_instances');
    }
};
