<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which schedule/shift an employee is under, effective-dated —
     * deliberately a separate assignment table rather than a plain
     * schedule_id column on `employees`, for two reasons: (1) Phase 5's
     * `employees` table intentionally omitted schedule/shift columns
     * since no valid FK target existed yet (see its migration comment),
     * and it is not modified here per "do not refactor unrelated
     * Phase 1-5 code unless required"; (2) docs/DATABASE.md §6 lists
     * "schedule reference"/"shift reference" as employee fields, but an
     * assignment table better satisfies the effective-dating principle
     * applied everywhere else in HERO (docs/ARCHITECTURE.md §10/§15)
     * without requiring a parallel history table the way the Phase 5
     * organizational snapshot needed one.
     *
     * The CURRENT assignment for an employee is the row with the latest
     * effective_date where end_date is null or in the future; end_date
     * is set (not deleted) when an assignment is superseded — an
     * append-only pattern, matching employee_organization_histories.
     */
    public function up(): void
    {
        Schema::create('employee_schedule_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('work_schedule_id');
            $table->unsignedBigInteger('shift_id')->nullable();

            $table->date('effective_date');
            $table->date('end_date')->nullable();

            $table->timestamps();

            // Historical/assignment-tracking record — no soft delete
            // (ADR-6), matching employee_organization_histories.

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['work_schedule_id', 'company_id'], 'esa_work_schedule_fk')
                ->references(['id', 'company_id'])->on('work_schedules')
                ->restrictOnDelete();

            $table->foreign(['shift_id', 'company_id'])
                ->references(['id', 'company_id'])->on('shifts')
                ->restrictOnDelete();

            $table->index(['company_id', 'employee_id', 'effective_date'], 'esa_company_employee_effective_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_schedule_assignments');
    }
};
