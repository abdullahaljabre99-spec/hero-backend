<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §25 "payroll_periods"; docs/MODULES.md §20 "Payroll
 * lock module"; docs/WORKFLOWS.md §21 "Closure". Workflow/audit-bearing
 * -> no soft delete (ADR-6).
 *
 * Status machine (docs/DATABASE.md §25 "must distinguish open/review/
 * final approval/closed"): open -> in_review -> approved -> closed.
 * Exceptional reopen (closed -> open) is a separate, highly-audited
 * action (docs/MODULES.md §20) captured via the reopened_by/reopened_at/
 * reopen_reason columns below rather than a full audit-log table, mirroring the
 * decided_by/at/reason pattern already used on overtime_assignments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('period_label');
            $table->date('start_date');
            $table->date('end_date');
            $table->date('payment_date')->nullable();
            $table->string('currency');

            $table->string('status')->default('open'); // open | in_review | approved | closed

            $table->unsignedBigInteger('created_by_user_id')->nullable();

            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->timestamp('submitted_at')->nullable();

            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->unsignedBigInteger('closed_by_user_id')->nullable();
            $table->timestamp('closed_at')->nullable();

            // Exceptional reopen — docs/MODULES.md §20 "Exceptional
            // reopening is limited to the authorities defined in the
            // modification document and is highly audited." The specific
            // authority/role is a company/platform role-assignment
            // decision (existing Role/Permission system), not something
            // this phase hard-codes; the mechanism itself requires the
            // distinct `payroll.periods.reopen` permission (never granted
            // by default — see PermissionSeeder) and always requires a
            // reason.
            $table->unsignedBigInteger('reopened_by_user_id')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->text('reopen_reason')->nullable();

            $table->timestamps();

            $table->unique(['company_id', 'start_date', 'end_date']);
            $table->index(['company_id', 'status']);
            // Composite-FK support for payroll_employee_records.
            $table->unique(['id', 'company_id'], 'payroll_periods_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_periods');
    }
};
