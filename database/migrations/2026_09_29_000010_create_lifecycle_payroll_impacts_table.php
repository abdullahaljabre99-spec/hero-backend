<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Normalized trace of a salary-affecting lifecycle operation's effect on ONE
 * closed payroll period (ADR-36). A salary change / promotion can touch
 * several closed periods, but retroactive_adjustments allows a given
 * (employee, source_type, source_id) only once (ADR-29 §3), so each
 * per-period impact gets its own id which is then used as the retroactive
 * adjustment's source_id. The closed payroll itself is never modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lifecycle_payroll_impacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->string('source_type');               // salary_change | promotion
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('payroll_period_id');

            $table->foreignId('retroactive_adjustment_id')->nullable()
                ->constrained('retroactive_adjustments')->restrictOnDelete();

            $table->string('salary_currency', 3)->nullable();
            $table->decimal('old_salary', 15, 2);
            $table->decimal('new_salary', 15, 2);
            $table->string('period_currency', 3);
            $table->decimal('fraction', 8, 6);
            $table->decimal('amount', 14, 2);
            $table->string('direction'); // addition | deduction

            $table->timestamps();

            $table->unique(['source_type', 'source_id', 'payroll_period_id'], 'lifecycle_impacts_source_period_unique');
            $table->index(['company_id', 'employee_id']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();
            $table->foreign(['payroll_period_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_periods')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lifecycle_payroll_impacts');
    }
};
