<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * THE snapshot table (docs/DECISIONS.md ADR-17). Created once when a
     * workflow_instance starts, by copying the matched condition set's
     * workflow_definition_steps rows verbatim. Never re-derived from the
     * live definition afterward — later definition/step edits cannot alter
     * an existing instance's steps, satisfying the historical-stability
     * requirement.
     */
    public function up(): void
    {
        Schema::create('workflow_instance_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_instance_id')->constrained('workflow_instances')->cascadeOnDelete();

            $table->unsignedInteger('step_order');
            $table->string('name');
            $table->string('approver_strategy_type');
            $table->json('approver_strategy_config')->nullable();
            $table->boolean('is_final_approval')->default(false);

            $table->string('status')->default('pending');

            $table->string('resolution_status')->default('unresolved');
            $table->foreignId('resolved_approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_error')->nullable();

            $table->foreignId('acted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acted_at')->nullable();

            $table->timestamps();

            $table->unique(['workflow_instance_id', 'step_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_instance_steps');
    }
};
