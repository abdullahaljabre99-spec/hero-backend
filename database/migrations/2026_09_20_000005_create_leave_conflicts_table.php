<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/MODULES.md §16 "Leave conflict module" and docs/WORKFLOWS.md §9/§29
 * ("Conflict policy" — no hidden resolution, preserve both operations, mark
 * review-needed, require explicit resolution, audit result).
 *
 * Workflow/audit-bearing -> no soft delete (ADR-6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_conflicts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_request_id');
            $table->date('conflict_date');

            // punch_on_approved_leave | overtime_on_approved_leave
            $table->string('conflict_type');

            // Reference to whichever record triggered the conflict (an
            // attendance_raw_movements row id, or an overtime_assignments row id
            // once Phase 8 exists). Kept generic/nullable rather than a hard FK
            // into a module whose source wasn't supplied for this chat.
            $table->string('related_type')->nullable();
            $table->unsignedBigInteger('related_id')->nullable();

            $table->string('status')->default('open'); // open | resolved
            $table->text('resolution_note')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['leave_request_id', 'company_id'])
                ->references(['id', 'company_id'])->on('leave_requests')
                ->cascadeOnDelete();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'employee_id', 'conflict_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_conflicts');
    }
};
