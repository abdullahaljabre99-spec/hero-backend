<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `conditions` is JSON: the condition rule is inherently variable-shape
     * per company/operation (department match, amount threshold, etc. — see
     * docs/WORKFLOWS.md §4). It is evaluated at runtime by
     * ConditionSetSelector, never used as a query/join dimension, so JSON
     * is the pragmatic choice here and does not violate the project's
     * general "avoid JSON for critical business data" convention
     * (docs/DATABASE.md §46 in CLAUDE.md) — see docs/DECISIONS.md ADR-16.
     */
    public function up(): void
    {
        Schema::create('workflow_condition_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_definition_id')->constrained('workflow_definitions')->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('priority')->default(0);
            $table->json('conditions')->nullable();
            $table->boolean('is_default')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['workflow_definition_id', 'name']);
            $table->index(['workflow_definition_id', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_condition_sets');
    }
};
