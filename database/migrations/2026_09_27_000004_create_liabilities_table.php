<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §32 / docs/MODULES.md §23: a separate, traceable
 * liability register. `source_type`/`source_id` is an open reference
 * (this phase only ever writes `financial_request`), same pattern as
 * payroll_lines.source_type / retroactive_adjustments.source_type
 * (ADR-27/29). No soft delete — history is preserved by keeping the row
 * (status becomes `closed`), never by deleting it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('liabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');

            $table->string('source_type');
            $table->unsignedBigInteger('source_id');

            $table->decimal('original_amount', 14, 2);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('remaining_amount', 14, 2);
            $table->string('currency');

            $table->string('status')->default('active'); // active|closed|overdue|partially_paid

            $table->date('opened_at');
            $table->timestamp('closed_at')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')->cascadeOnDelete();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liabilities');
    }
};
