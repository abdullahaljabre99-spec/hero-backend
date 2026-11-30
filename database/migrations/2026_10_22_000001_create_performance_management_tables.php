<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance management (spec Article 59). Company-defined evaluation templates with criteria
 * (name, description, weight, evaluation method), per-stage scores and an append-only event log.
 * No soft deletes: evaluations are historical records (spec Article 81).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            // Spec Article 59 workflow: "self-assessment if enabled" is a per-template company choice.
            $table->boolean('self_assessment_enabled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('performance_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('template_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('weight', 8, 4);
            $table->string('evaluation_method');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'template_id']);
            $table->foreign(['template_id', 'company_id'])
                ->references(['id', 'company_id'])->on('performance_templates')
                ->cascadeOnDelete();
        });

        Schema::create('performance_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('template_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('period_label');
            // awaiting_self_assessment | awaiting_manager | awaiting_hr | awaiting_approval | approved | closed
            $table->string('status');
            // Snapshot of the template flag at opening time; later template changes never alter the route.
            $table->boolean('self_assessment_enabled');
            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->foreign(['template_id', 'company_id'])
                ->references(['id', 'company_id'])->on('performance_templates');
            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();
        });

        Schema::create('performance_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('evaluation_id');
            $table->unsignedBigInteger('criterion_id');
            $table->string('stage'); // self | manager | hr
            $table->decimal('score', 10, 4)->nullable();
            $table->text('comments')->nullable();
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['evaluation_id', 'criterion_id', 'stage']);
            $table->foreign(['evaluation_id', 'company_id'])
                ->references(['id', 'company_id'])->on('performance_evaluations')
                ->cascadeOnDelete();
            $table->foreign(['criterion_id', 'company_id'])
                ->references(['id', 'company_id'])->on('performance_criteria');
        });

        Schema::create('performance_evaluation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('evaluation_id');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'evaluation_id']);
            $table->foreign(['evaluation_id', 'company_id'])
                ->references(['id', 'company_id'])->on('performance_evaluations')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_evaluation_events');
        Schema::dropIfExists('performance_scores');
        Schema::dropIfExists('performance_evaluations');
        Schema::dropIfExists('performance_criteria');
        Schema::dropIfExists('performance_templates');
    }
};
