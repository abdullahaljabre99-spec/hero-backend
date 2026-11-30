<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §24 "payroll_components". Reference/configuration
 * table (like leave_types) — soft delete IS appropriate here per
 * docs/ARCHITECTURE.md §15A ("deactivating ... a payroll component
 * definition that is no longer offered but must not vanish from
 * historical references" is explicitly given as a soft-delete example).
 * Deactivation is via `status`, not deletion, mirroring leave_types.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('name');
            $table->string('code');
            $table->string('type'); // addition | deduction
            $table->string('amount_type'); // fixed | percentage

            // docs/DATABASE.md §26 keeps separate allowances/incentives/
            // commissions totals on payroll_employee_records; a plain
            // payroll_component has no structural way to distinguish
            // those without a label, so the creating company classifies
            // it here. Purely a routing label chosen by the company, not
            // an invented calculation rule.
            $table->string('category')->default('other'); // allowance | incentive | commission | other

            // Exactly one of these is meaningful, depending on amount_type.
            $table->decimal('fixed_amount', 14, 2)->nullable();
            $table->decimal('percentage_value', 7, 4)->nullable();

            // docs/DATABASE.md §24 "calculation method" — the documented
            // methods this phase implements (see
            // docs/DECISIONS.md ADR-23): fixed value, or a percentage of
            // the employee's base salary. No other base is defined
            // anywhere in the source docs, so no other method is invented.
            $table->string('calculation_method')->default('fixed_or_percentage_of_base');

            $table->string('currency')->nullable(); // null = period/company default currency

            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();

            $table->boolean('show_on_payslip')->default(true);
            $table->boolean('affects_net')->default(true);

            $table->string('status')->default('active'); // active | inactive

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
            $table->unique(['id', 'company_id'], 'payroll_components_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_components');
    }
};
