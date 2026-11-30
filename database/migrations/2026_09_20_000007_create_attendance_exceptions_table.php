<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/DATABASE.md §18, docs/MODULES.md §13. Cases per the spec:
     * missing_in, missing_out, duplicate_punch, outside_shift,
     * potential_absence, conflict_needing_review.
     *
     * docs/CLAUDE.md §42/docs/WORKFLOWS.md §29 ("never silently resolve
     * conflicts... detect, preserve, mark review-needed, present to an
     * authorized user, require explicit resolution, audit result") is
     * implemented as: this table is append-only detection output, and
     * resolution requires an explicit resolved_by/resolved_at/
     * resolution_note — never an automatic status flip.
     */
    public function up(): void
    {
        Schema::create('attendance_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->unsignedBigInteger('attendance_daily_result_id')->nullable();

            $table->string('exception_type');
            // open|resolved
            $table->string('status')->default('open');

            $table->text('details')->nullable();

            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['attendance_daily_result_id', 'company_id'], 'ae_daily_result_fk')
                ->references(['id', 'company_id'])->on('attendance_daily_results')
                ->cascadeOnDelete();

            $table->foreign('resolved_by_user_id')
                ->references('id')->on('users')
                ->nullOnDelete();

            $table->index(['company_id', 'employee_id', 'date']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_exceptions');
    }
};
