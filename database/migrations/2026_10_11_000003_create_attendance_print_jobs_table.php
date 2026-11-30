<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One print job per raw movement (unique on company_id + raw_movement_id): that unique key is what
 * prevents duplicate receipts. The raw movement itself is never modified by printing.
 * Statuses: pending, printing, printed, failed (will auto-retry), dead (attempts exhausted),
 * unrouted (no printer matched), uncertain (worker died mid-print; may have printed), cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('raw_movement_id');
            $table->unsignedBigInteger('printer_id')->nullable();

            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('printed_at')->nullable();

            $table->string('last_error_code', 50)->nullable();
            $table->string('last_error', 300)->nullable();

            $table->unsignedSmallInteger('manual_retries')->default(0);
            $table->foreignId('last_retried_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['company_id', 'raw_movement_id'], 'apj_company_movement_unique');
            $table->unique(['id', 'company_id']);
            $table->index(['status', 'next_attempt_at'], 'apj_status_next_idx');
            $table->index(['company_id', 'status', 'created_at'], 'apj_company_status_idx');

            $table->foreign(['raw_movement_id', 'company_id'], 'apj_movement_company_fk')
                ->references(['id', 'company_id'])->on('attendance_raw_movements')
                ->restrictOnDelete();
            $table->foreign(['printer_id', 'company_id'], 'apj_printer_company_fk')
                ->references(['id', 'company_id'])->on('attendance_printers')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_print_jobs');
    }
};
