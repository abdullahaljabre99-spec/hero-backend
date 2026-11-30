<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * approver_strategy_config is JSON for the same reason as
     * workflow_condition_sets.conditions — its shape depends entirely on
     * approver_strategy_type (e.g. {"job_title_code": "HR-MGR"} vs
     * {"role_code": "HR"}), and is opaque to the engine itself, only
     * meaningful to whichever ApproverResolver implementation later
     * phases bind. See docs/DECISIONS.md ADR-16.
     */
    public function up(): void
    {
        Schema::create('workflow_definition_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_condition_set_id')->constrained('workflow_condition_sets')->cascadeOnDelete();
            $table->unsignedInteger('step_order');
            $table->string('name');
            $table->string('approver_strategy_type');
            $table->json('approver_strategy_config')->nullable();
            $table->boolean('is_final_approval')->default(false);
            $table->timestamps();

            $table->unique(['workflow_condition_set_id', 'step_order'], 'wds_condition_set_step_order_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_definition_steps');
    }
};
