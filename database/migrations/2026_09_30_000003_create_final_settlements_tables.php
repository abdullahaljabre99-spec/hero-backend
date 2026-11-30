<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 (ADR-40/41). The final settlement is its own auditable entity.
 * Each (re)calculation is a numbered, immutable version: lines of earlier
 * versions are kept, never overwritten. Money is decimal; arithmetic is
 * bcmath (Payroll Money). A closed settlement is never modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('final_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('termination_case_id');
            $table->unsignedBigInteger('employee_id');

            $table->string('status')->default('calculated');
            $table->string('currency', 3);
            $table->unsignedInteger('calculation_version')->default(0);

            // Reproducibility context of the CURRENT version.
            $table->date('salary_from_date')->nullable();
            $table->date('salary_to_date');
            $table->unsignedInteger('window_days')->default(0);
            $table->unsignedInteger('standard_month_days')->default(0);
            $table->decimal('daily_rate', 14, 6)->default(0);

            $table->decimal('total_dues', 14, 2)->default(0);
            $table->decimal('total_deductions', 14, 2)->default(0);
            $table->decimal('net_amount', 14, 2)->default(0);      // dues - deductions (signed)
            $table->decimal('payable_amount', 14, 2)->default(0);  // max(net, 0)
            $table->decimal('shortfall_amount', 14, 2)->default(0); // max(-net, 0)

            $table->unsignedBigInteger('workflow_instance_id')->nullable();
            $table->string('payment_reference')->nullable();

            $table->foreignId('calculated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('calculated_at')->nullable();
            $table->foreignId('hr_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hr_reviewed_at')->nullable();
            $table->foreignId('finance_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finance_reviewed_at')->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('paid_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->text('decision_reason')->nullable();

            $table->timestamps();

            // One settlement per termination case = no duplicate settlement.
            $table->unique('termination_case_id');
            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'status']);

            $table->foreign(['termination_case_id', 'company_id'], 'fs_case_fk')
                ->references(['id', 'company_id'])->on('termination_cases')
                ->restrictOnDelete();
            $table->foreign(['employee_id', 'company_id'], 'fs_employee_fk')
                ->references(['id', 'company_id'])->on('employees')
                ->restrictOnDelete();
        });

        Schema::create('final_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('final_settlement_id');
            $table->unsignedInteger('calculation_version');

            $table->string('direction'); // due | deduction
            // salary|accrued_leave|overtime|allowance|incentive|commission|other_due|
            // advance|loan|liability|asset|absence|payroll_overpayment|other_deduction
            $table->string('category');
            $table->string('description');
            $table->decimal('quantity', 12, 4)->nullable(); // days etc. the amount was derived from
            $table->decimal('amount', 14, 2); // always positive, in the settlement currency
            $table->string('currency', 3);

            $table->decimal('source_amount', 14, 2)->nullable();
            $table->string('source_currency', 3)->nullable();
            $table->string('exchange_rate')->nullable();
            $table->string('exchange_rate_source')->nullable();

            // Traceability to the authoritative record the amount was taken from.
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('basis')->nullable();
            $table->boolean('is_manual')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['final_settlement_id', 'calculation_version'], 'fsl_version_idx');
            $table->foreign(['final_settlement_id', 'company_id'], 'fsl_settlement_fk')
                ->references(['id', 'company_id'])->on('final_settlements')
                ->restrictOnDelete();
        });

        // Overpayment of CLOSED payroll after the termination date. The closed
        // period is never touched; this is the separate, referenced corrective
        // item (mirrors lifecycle_payroll_impacts, ADR-36) netted in the settlement.
        Schema::create('termination_payroll_impacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('termination_case_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('payroll_period_id');
            $table->unsignedBigInteger('payroll_employee_record_id');
            $table->date('affected_from');
            $table->date('affected_to');
            $table->unsignedInteger('affected_days');
            $table->unsignedInteger('period_days');
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3);
            $table->string('direction')->default('deduction');
            $table->text('explanation');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['termination_case_id', 'payroll_period_id'], 'tpi_case_period_unique');
            $table->foreign(['termination_case_id', 'company_id'], 'tpi_case_fk')
                ->references(['id', 'company_id'])->on('termination_cases')
                ->restrictOnDelete();
            $table->foreign(['payroll_period_id', 'company_id'], 'tpi_period_fk')
                ->references(['id', 'company_id'])->on('payroll_periods')
                ->restrictOnDelete();
        });

        // Phase 12 contracts: additive link only; no historical column is rewritten.
        Schema::table('contracts', function (Blueprint $table) {
            $table->unsignedBigInteger('terminated_by_case_id')->nullable()->after('replaced_by_contract_id');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('terminated_by_case_id');
        });
        Schema::dropIfExists('termination_payroll_impacts');
        Schema::dropIfExists('final_settlement_lines');
        Schema::dropIfExists('final_settlements');
    }
};
