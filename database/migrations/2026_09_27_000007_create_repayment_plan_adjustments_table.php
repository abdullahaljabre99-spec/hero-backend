<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §33 "A formal adjustment operation is required." The
 * append-only history mechanism for changes to a repayment plan after
 * repayment has started (ADR-33) — same audit pattern as
 * retroactive_adjustments: never rewrite, always record a new row with a
 * full before/after snapshot. No soft delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repayment_plan_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('repayment_plan_id');

            $table->string('adjustment_type'); // open vocabulary: reschedule, amount_change, ...
            $table->text('reason');
            $table->json('previous_state');
            $table->json('new_state');

            $table->unsignedBigInteger('created_by_user_id');

            $table->timestamps();

            $table->foreign(['repayment_plan_id', 'company_id'])
                ->references(['id', 'company_id'])->on('repayment_plans')->cascadeOnDelete();

            $table->index(['company_id', 'repayment_plan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repayment_plan_adjustments');
    }
};
