<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shift definitions (docs/DATABASE.md §12). Shift & Scheduling is
     * bundled into Phase 6 by CLAUDE.md's own implementation-order list
     * ("Phase 6 — Attendance: ... Shifts, Attendance calculation, ...").
     *
     * Overnight shifts must be representable (docs/DATABASE.md §12):
     * start_time/end_time are plain TIME columns; when end_time <
     * start_time the shift is treated as crossing midnight by the
     * calculation engine (see AttendanceCalculationService), not by a
     * separate boolean flag — this keeps the schema minimal and lets the
     * comparison itself carry the meaning.
     */
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('name');
            $table->string('code');
            $table->time('start_time');
            $table->time('end_time');

            // Break definition kept minimal/generic per docs/DATABASE.md
            // §12 ("break definition") — a single paid/unpaid break
            // window is the common case; the spec does not enumerate a
            // multi-break structure.
            $table->unsignedSmallInteger('break_minutes')->default(0);

            // Workdays as a simple comma-free JSON array of ISO weekday
            // numbers (1=Monday..7=Sunday), e.g. [1,2,3,4,5]. No richer
            // structure is specified.
            $table->json('workdays');

            $table->unsignedSmallInteger('grace_period_minutes')->default(0);
            $table->unsignedSmallInteger('late_threshold_minutes')->default(0);
            $table->unsignedSmallInteger('early_exit_threshold_minutes')->default(0);

            // Night-shift/overtime rule fields per docs/DATABASE.md §12
            // are left as simple boolean/nullable flags: the source does
            // not define a night-differential calculation formula, and
            // Overtime itself is Phase 8 — inventing a calculation here
            // would be out of bounds.
            $table->boolean('is_night_shift')->default(false);
            $table->unsignedSmallInteger('overtime_allowed_after_minutes')->nullable();

            $table->string('status')->default('active');

            $table->timestamps();
            // Reference/config data: soft delete is permitted here per
            // ADR-6 (deactivating a shift template is a legitimate
            // lifecycle state), unlike attendance transaction tables.
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shifts');
    }
};
