<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §8 "contracts" (Phase 12). A contract is a historical,
 * audit-bearing record: no soft delete (ADR-6), old contracts stay as
 * `expired`/`replaced` rows and are never removed. `contract_type` is an
 * open company vocabulary (not a DB/PHP enum). `salary_amount` /
 * `salary_currency` are the documented "salary reference" only — payroll
 * keeps reading employees.current_salary (ADR-35).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            $table->string('contract_type');
            $table->date('start_date');
            $table->date('end_date')->nullable();

            $table->decimal('salary_amount', 15, 2)->nullable();
            $table->string('salary_currency', 3)->nullable();

            $table->string('status')->default('active'); // active | expired | replaced
            $table->string('file_reference')->nullable();
            $table->text('notes')->nullable();

            $table->unsignedBigInteger('replaced_by_contract_id')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id', 'start_date']);
            $table->index(['company_id', 'status', 'end_date']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['replaced_by_contract_id', 'company_id'])
                ->references(['id', 'company_id'])->on('contracts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
