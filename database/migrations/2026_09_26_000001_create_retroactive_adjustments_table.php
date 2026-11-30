<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §29 "Retroactive adjustments / arrears" — Phase 10.
 * Financial/audit-bearing record -> no soft delete (ADR-6). Every
 * monetary column is `decimal`, never float/double (docs/CLAUDE.md §47).
 *
 * `source_type` is a plain string, deliberately left open (not a DB/PHP
 * enum) for the same reason `payroll_lines.source_type` is
 * (docs/DECISIONS.md ADR-27/ADR-29): future trigger sources
 * (docs/MODULES.md §21 "attendance correction, leave approval/change,
 * financial correction, other approved operation") must be addable
 * without a schema migration. This phase only ever writes
 * `attendance_correction` and `manual`.
 *
 * `status` IS a closed lifecycle (pending -> assigned -> applied) — see
 * App\Domain\Payroll\Enums\RetroactiveAdjustmentStatus and ADR-29 — this
 * is the adjustment's own internal state machine, not an open vocabulary
 * like source_type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retroactive_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            // Original (closed) period this adjustment corrects, and the
            // next open period it is carried into (nullable until the
            // resolution step assigns one — docs/DATABASE.md §29
            // "target_open_period_id nullable until assigned").
            $table->unsignedBigInteger('original_period_id');
            $table->unsignedBigInteger('target_open_period_id')->nullable();

            $table->string('source_type');
            $table->unsignedBigInteger('source_id')->nullable();

            $table->decimal('amount', 14, 2);
            $table->string('direction'); // addition | deduction
            $table->string('currency');

            $table->text('explanation');

            $table->string('status')->default('pending'); // pending | assigned | applied

            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamp('applied_at')->nullable();

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['original_period_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_periods')
                ->cascadeOnDelete();

            $table->foreign(['target_open_period_id', 'company_id'])
                ->references(['id', 'company_id'])->on('payroll_periods')
                ->cascadeOnDelete();

            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status']);
            $table->index(['source_type', 'source_id']);
            $table->index(['target_open_period_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retroactive_adjustments');
    }
};
