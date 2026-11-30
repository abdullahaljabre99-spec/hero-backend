<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §23 "overtime_results": tracks actual evidence and
 * calculation for an approved overtime_assignments row. Workflow/
 * audit-bearing -> no soft delete (ADR-6).
 *
 * One result row per assignment (1:1) — an assignment always covers a
 * single date/task, so re-calculation overwrites this row (bumping
 * calculation_version), the same overwrite-not-duplicate pattern already
 * established by attendance_daily_results.
 *
 * Phase 8 scope boundary (see PATCH_NOTES.txt / implementation report):
 * status only ever reaches `approved_for_payroll` in this phase. `paid`
 * and `closed` (docs/DATABASE.md §23 state list) are Payroll's (Phase 9)
 * responsibility — this table does not fake that transition
 * (docs/CLAUDE.md §56 "never fake functionality").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('overtime_assignment_id');
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->unsignedBigInteger('shift_id')->nullable();

            // The attendance_daily_results row used as evidence, if any
            // (docs/DATABASE.md §23 "attendance evidence"). Nullable
            // because a result can exist in pending_calculation /
            // insufficient_evidence with no evidence row yet found.
            $table->unsignedBigInteger('attendance_daily_result_id')->nullable();

            $table->unsignedInteger('expected_minutes')->default(0);

            // Raw observed excess-time evidence from Attendance
            // (never treated as approved/payable on its own —
            // docs/CLAUDE.md §13/§20).
            $table->unsignedInteger('actual_minutes')->nullable();

            // Set only once an authorized user completes Hours Approval;
            // may differ from actual_minutes per company policy/rounding
            // (docs/WORKFLOWS.md §11 "actual hours lower/higher than
            // assignment follow company policy").
            $table->unsignedInteger('approved_minutes')->nullable();

            $table->string('day_type')->default('normal'); // normal | weekend | holiday

            $table->string('calculation_method')->default('v1');
            $table->unsignedInteger('calculation_version')->default(0);

            $table->string('status')->default('pending_calculation');
            // pending_calculation | insufficient_evidence | pending_hours_approval
            // | rejected | approved_for_payroll

            $table->timestamp('calculated_at')->nullable();

            $table->unsignedBigInteger('hours_decided_by_user_id')->nullable();
            $table->timestamp('hours_decided_at')->nullable();
            $table->text('rejection_reason')->nullable();

            // Set when status transitions to approved_for_payroll — the
            // documented handoff point for Payroll (Phase 9) to consume
            // this record as an input (docs/ARCHITECTURE.md §16 "Overtime
            // Approved for Payroll -> Attendance Evidence -> Overtime
            // Record -> Payroll Component / Input").
            $table->timestamp('payroll_ready_at')->nullable();

            $table->timestamps();

            $table->foreign(['overtime_assignment_id', 'company_id'])
                ->references(['id', 'company_id'])->on('overtime_assignments')
                ->cascadeOnDelete();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['shift_id', 'company_id'])
                ->references(['id', 'company_id'])->on('shifts')
                ->restrictOnDelete();

            $table->unique(['overtime_assignment_id', 'company_id'], 'overtime_results_assignment_company_unique');
            $table->index(['company_id', 'employee_id', 'status']);
            $table->index(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_results');
    }
};
