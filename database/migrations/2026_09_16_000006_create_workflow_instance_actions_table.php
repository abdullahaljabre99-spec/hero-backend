<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only history. Rows here are created, never updated — no
     * application code path performs an UPDATE against this table, which
     * is how "durable, non-rewritable history" (prompt §11) is enforced
     * in practice, not by a database trigger.
     */
    public function up(): void
    {
        Schema::create('workflow_instance_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_instance_id')->constrained('workflow_instances')->cascadeOnDelete();
            $table->foreignId('workflow_instance_step_id')->nullable()->constrained('workflow_instance_steps')->nullOnDelete();

            $table->string('action');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(['workflow_instance_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_instance_actions');
    }
};
