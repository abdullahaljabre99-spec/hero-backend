<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §28 "payroll_manual_adjustments": "Manual adjustment
 * permission is independent and must be audited." Financial/audit
 * record -> no soft delete (ADR-6). Enforced only while the target
 * period is not closed (PayrollLockService), and only via the
 * distinct `payroll.manual_adjustments.manage` permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_manual_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('payroll_period_id');
            $table->unsignedBigInteger('payroll_employee_record_id');

            $table->decimal('previous_value', 14, 2)->nullable();
            $table->decimal('new_value', 14, 2);
            $table->decimal('delta', 14, 2);
            $table->string('direction'); // addition | deduction
            $table->text('reason');

            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign(['payroll_period_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_periods')
                ->cascadeOnDelete();

            $table->foreign(['payroll_employee_record_id', 'company_id'], 'pma_record_fk')
                ->references(['id', 'company_id'])->on('payroll_employee_records')
                ->cascadeOnDelete();

            $table->index(['company_id', 'payroll_employee_record_id'], 'pma_company_record_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_manual_adjustments');
    }
};
