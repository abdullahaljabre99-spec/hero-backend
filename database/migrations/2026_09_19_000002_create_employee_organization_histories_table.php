<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Historical structure for employee organization changes
     * (docs/DATABASE.md §7, docs/WORKFLOWS.md §6/§25, ADR-6). Rows here
     * are append-only: a transfer NEVER updates or deletes a prior row,
     * and the `employees` current-snapshot columns are updated
     * separately, in the same transaction, by the action that writes
     * this history (see App\Application\Actions\Employee\
     * TransferEmployeeAction).
     *
     * Composite FK targets assume every Phase 2 organization table
     * (branches, departments, sections, units, job_titles) carries the
     * same (id, company_id) unique constraint already confirmed present
     * on branches/departments/sections/units. This is the same
     * carried-forward assumption documented on the employees migration;
     * if job_titles lacks it, `php artisan migrate` will fail naming
     * that exact table.
     *
     * No `deleted_at` column: this is a historical/audit-bearing record
     * per ADR-6 / docs/DATABASE.md §44 and must never use soft delete.
     */
    public function up(): void
    {
        Schema::create('employee_organization_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->foreignId('employee_id');

            $table->unsignedBigInteger('previous_branch_id')->nullable();
            $table->unsignedBigInteger('new_branch_id')->nullable();

            $table->unsignedBigInteger('previous_department_id')->nullable();
            $table->unsignedBigInteger('new_department_id')->nullable();

            $table->unsignedBigInteger('previous_section_id')->nullable();
            $table->unsignedBigInteger('new_section_id')->nullable();

            $table->unsignedBigInteger('previous_unit_id')->nullable();
            $table->unsignedBigInteger('new_unit_id')->nullable();

            $table->unsignedBigInteger('previous_job_id')->nullable();
            $table->unsignedBigInteger('new_job_id')->nullable();

            $table->unsignedBigInteger('previous_manager_id')->nullable();
            $table->unsignedBigInteger('new_manager_id')->nullable();

            $table->date('effective_date');
            $table->string('reason')->nullable();

            // "source operation id" per docs/DATABASE.md §7 — kept as a
            // plain nullable reference (no FK) because Phase 5 has only
            // one source operation type (a direct transfer). Future
            // modules (Transfer/Promotion, Phase 12) that also write
            // organizational history will populate this against their
            // own operation tables; inventing a polymorphic/typed
            // reference now for operations that do not exist yet would
            // be schema speculation.
            $table->unsignedBigInteger('source_operation_id')->nullable();

            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // Column order matches the confirmed convention: local FK
            // column first, then company_id, referencing the parent's
            // (id, company_id) index in that same order — see the note
            // on create_employees_table.php.
            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['previous_branch_id', 'company_id'], 'eoh_prev_branch_fk')
                ->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['new_branch_id', 'company_id'], 'eoh_new_branch_fk')
                ->references(['id', 'company_id'])->on('branches')->restrictOnDelete();

            $table->foreign(['previous_department_id', 'company_id'], 'eoh_prev_dept_fk')
                ->references(['id', 'company_id'])->on('departments')->restrictOnDelete();
            $table->foreign(['new_department_id', 'company_id'], 'eoh_new_dept_fk')
                ->references(['id', 'company_id'])->on('departments')->restrictOnDelete();

            $table->foreign(['previous_section_id', 'company_id'], 'eoh_prev_section_fk')
                ->references(['id', 'company_id'])->on('sections')->restrictOnDelete();
            $table->foreign(['new_section_id', 'company_id'], 'eoh_new_section_fk')
                ->references(['id', 'company_id'])->on('sections')->restrictOnDelete();

            $table->foreign(['previous_unit_id', 'company_id'], 'eoh_prev_unit_fk')
                ->references(['id', 'company_id'])->on('units')->restrictOnDelete();
            $table->foreign(['new_unit_id', 'company_id'], 'eoh_new_unit_fk')
                ->references(['id', 'company_id'])->on('units')->restrictOnDelete();

            $table->foreign(['previous_job_id', 'company_id'], 'eoh_prev_job_fk')
                ->references(['id', 'company_id'])->on('job_titles')->restrictOnDelete();
            $table->foreign(['new_job_id', 'company_id'], 'eoh_new_job_fk')
                ->references(['id', 'company_id'])->on('job_titles')->restrictOnDelete();

            $table->foreign(['previous_manager_id', 'company_id'], 'eoh_prev_manager_fk')
                ->references(['id', 'company_id'])->on('employees')->restrictOnDelete();
            $table->foreign(['new_manager_id', 'company_id'], 'eoh_new_manager_fk')
                ->references(['id', 'company_id'])->on('employees')->restrictOnDelete();

            $table->index(['company_id', 'employee_id', 'effective_date'], 'eoh_company_employee_effective_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_organization_histories');
    }
};
