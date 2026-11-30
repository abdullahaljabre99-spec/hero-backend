<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/DATABASE.md §15. THE immutable source record. No update/
     * delete is exposed through normal business flows anywhere in this
     * phase (see AttendanceRawMovement model docblock and the absence
     * of an update/destroy route). employee_id is nullable because a
     * device event may arrive for an employee_number the system cannot
     * yet resolve (docs/DATABASE.md §15: "employee_id nullable if
     * unresolved").
     *
     * external_event_id + a unique index is the duplicate-detection
     * strategy (docs/ARCHITECTURE.md §19/§49: "use external identifiers
     * or a duplicate-detection strategy... a duplicate input must not
     * cause destruction of the original source movement"). Nullable
     * because not every ingestion source can supply a stable external
     * ID (e.g. manual entry).
     */
    public function up(): void
    {
        Schema::create('attendance_raw_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('employee_number')->nullable();

            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();

            $table->timestamp('occurred_at');
            $table->string('movement_type')->nullable(); // in|out|unknown — nullable per spec

            // Ingestion source, free-form per the no-vendor-coupling rule
            // (e.g. "manual", "webhook:zkteco", "connector:suprema").
            $table->string('source');

            $table->string('external_event_id')->nullable();
            $table->json('raw_payload')->nullable();

            $table->string('status')->default('received'); // received|processed|ignored
            $table->timestamp('imported_at')->useCurrent();

            $table->timestamps();

            // No softDeletes(): raw movements are never deleted through
            // any application path, soft or hard (ADR-6, docs/CLAUDE.md
            // §12 "the original movement must be preserved").

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->restrictOnDelete();

            $table->foreign(['device_id', 'company_id'])
                ->references(['id', 'company_id'])->on('attendance_devices')
                ->restrictOnDelete();

            $table->foreign(['branch_id', 'company_id'])
                ->references(['id', 'company_id'])->on('branches')
                ->restrictOnDelete();

            $table->unique(['company_id', 'device_id', 'external_event_id'], 'arm_company_device_event_unique');
            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id', 'occurred_at'], 'arm_company_employee_occurred_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_raw_movements');
    }
};
