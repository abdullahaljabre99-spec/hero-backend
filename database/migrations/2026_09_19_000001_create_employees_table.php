<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The `employees` table is the CURRENT organizational snapshot
     * (docs/DATABASE.md §6). Historical changes are recorded separately in
     * `employee_organization_histories` (see the next migration) and must
     * never be represented by overwriting rows here.
     *
     * All organizational FK columns follow the same composite
     * (company_id, X_id) -> (company_id, id) pattern already established
     * in Phase 2 (branches/departments/sections/units), so a cross-company
     * assignment is rejected at the database level, not only by
     * application validation. See create_branches_table.php for the
     * original rationale.
     *
     * Personal information: docs/DATABASE.md §6 says "personal
     * information" without enumerating a field set. Only first_name/
     * last_name are implemented here as the minimal identifying fields;
     * the full taxonomy (DOB, national ID, contact details, etc.) is
     * genuinely unspecified by the HERO source documents and is left
     * unimplemented rather than invented (see
     * PHASE5_IMPLEMENTATION_REPORT.md).
     *
     * Salary/schedule/shift/contract: docs/DATABASE.md §6 lists "salary
     * reference/current salary where appropriate" and "schedule
     * reference"/"shift reference" as fields ON the employee record
     * itself. Only a minimal passive current_salary/salary_currency
     * snapshot is added; schedule_id/shift_id are omitted entirely
     * because no `shifts`/`schedules` tables exist yet (Phase 6) — there
     * is no valid FK target to reference, so a placeholder column would
     * be schema speculation for a future phase, which is out of bounds
     * per the Phase 5 scope boundary.
     */
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('employee_number');

            $table->string('first_name');
            $table->string('last_name');

            // active/inactive/... — foundation for the lifecycle-state
            // requirement in docs/CLAUDE.md §11 ("only the status
            // foundation required by the specification"). Full
            // Termination/Final Settlement status machine is Phase 13.
            $table->string('status')->default('active');

            // Current organizational snapshot. Every column is nullable
            // at the schema level (an employee may exist before full
            // assignment is completed), paired with composite FKs below.
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('section_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('manager_id')->nullable();

            $table->date('hire_date')->nullable();
            $table->date('work_start_date')->nullable();

            $table->decimal('current_salary', 15, 2)->nullable();
            $table->string('salary_currency', 3)->nullable();

            $table->date('probation_start_date')->nullable();
            $table->date('probation_end_date')->nullable();
            $table->date('termination_date')->nullable();

            $table->timestamps();

            // employee_number unique per company, not globally (ADR-4).
            $table->unique(['company_id', 'employee_number']);

            // So users.employee_id (see the FK-add migration below) and
            // employee_organization_histories can both reference this
            // table compositely, matching the established pattern.
            $table->unique(['id', 'company_id']);

            // Column order matches the exact convention confirmed in
            // create_departments_table.php: foreign([local_col,
            // 'company_id'])->references(['id', 'company_id']) — i.e.
            // the local FK column first, matching the parent table's own
            // unique(['id', 'company_id']) index order. Reversing this
            // order (company_id first) does not match that index and
            // would fail at migrate time.
            $table->foreign(['branch_id', 'company_id'])
                ->references(['id', 'company_id'])->on('branches')
                ->restrictOnDelete();

            $table->foreign(['department_id', 'company_id'])
                ->references(['id', 'company_id'])->on('departments')
                ->restrictOnDelete();

            $table->foreign(['section_id', 'company_id'])
                ->references(['id', 'company_id'])->on('sections')
                ->restrictOnDelete();

            $table->foreign(['unit_id', 'company_id'])
                ->references(['id', 'company_id'])->on('units')
                ->restrictOnDelete();

            // References job_titles, NOT jobs — see
            // app/Domain/Organization/Models/Job.php's own documented
            // reason (Laravel's queue system already owns `jobs`).
            $table->foreign(['job_id', 'company_id'])
                ->references(['id', 'company_id'])->on('job_titles')
                ->restrictOnDelete();

            // Self-referential composite FK for the direct-manager
            // relationship. Company-safe by construction: a manager_id
            // can only reference an employee row sharing the same
            // company_id, because the composite target is
            // (id, company_id) on this same table.
            $table->foreign(['manager_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
