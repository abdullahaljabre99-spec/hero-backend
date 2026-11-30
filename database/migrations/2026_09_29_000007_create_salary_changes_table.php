<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-employee outcome of a salary change request (Phase 12). One row per
 * (request, employee): the individual old/new values of a bulk operation
 * are preserved and auditable. Executed rows are the employee's salary
 * history. No soft delete (ADR-6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('salary_change_request_id');
            $table->unsignedBigInteger('employee_id');

            $table->string('currency', 3)->nullable();
            $table->decimal('old_salary', 15, 2);
            $table->decimal('new_salary', 15, 2);
            $table->decimal('percentage', 8, 4)->nullable();
            $table->date('effective_date');

            $table->string('status')->default('pending'); // pending | executed
            $table->timestamp('executed_at')->nullable();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->unique(['salary_change_request_id', 'employee_id']);
            $table->index(['company_id', 'employee_id', 'effective_date']);

            $table->foreign(['salary_change_request_id', 'company_id'])
                ->references(['id', 'company_id'])->on('salary_change_requests')
                ->cascadeOnDelete();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_changes');
    }
};
