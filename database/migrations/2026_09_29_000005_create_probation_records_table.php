<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditable probation history (docs/WORKFLOWS.md §19, Phase 12). The
 * `employees.probation_*` columns stay the current snapshot (Leave reads
 * them); this table is the append-only decision record. No soft delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('probation_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            $table->date('start_date');
            $table->date('planned_end_date');
            $table->date('actual_end_date')->nullable();

            $table->string('status')->default('active'); // active | confirmed | terminated

            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->date('termination_effective_date')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id', 'status']);
            $table->index(['company_id', 'status', 'planned_end_date']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('probation_records');
    }
};
