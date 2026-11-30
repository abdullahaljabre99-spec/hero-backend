<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §11 "promotions" (Phase 12). Previous/new job, level and
 * salary are stored as snapshots so the record stays meaningful after the
 * job catalogue or salary changes. Same closed lifecycle as
 * salary_change_requests (ADR-35).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            $table->unsignedBigInteger('previous_job_id')->nullable();
            $table->unsignedBigInteger('new_job_id');
            $table->string('previous_level')->nullable();
            $table->string('new_level')->nullable();

            $table->decimal('previous_salary', 15, 2)->nullable();
            $table->decimal('new_salary', 15, 2)->nullable();
            $table->string('salary_currency', 3)->nullable();

            $table->date('effective_date');
            $table->text('reason');

            $table->string('status')->default('draft');
            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('executed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('executed_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();
            $table->foreign(['previous_job_id', 'company_id'])
                ->references(['id', 'company_id'])->on('job_titles')
                ->restrictOnDelete();
            $table->foreign(['new_job_id', 'company_id'])
                ->references(['id', 'company_id'])->on('job_titles')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};
