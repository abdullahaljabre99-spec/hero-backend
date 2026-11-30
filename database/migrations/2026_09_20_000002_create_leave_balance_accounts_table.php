<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §21 "Leave balances / leave_balance_accounts".
 *
 * One account per (employee, leave_type, period). This is the ledger *header*;
 * actual movements live in leave_balance_entries (append-only). No soft delete:
 * this is a transactional/financial-adjacent record, not reference/configuration
 * data, per ADR-6 / DATABASE.md §44.
 *
 * Composite FK convention re-used from Phase 5/6:
 * foreign([local_col, 'company_id'])->references(['id', 'company_id']).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_balance_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->unsignedSmallInteger('period_year');

            // Cached/denormalized running totals for fast reads. leave_balance_entries
            // remains the source of truth; these columns are recomputed by
            // LeaveBalanceService every time an entry is posted (never hand-edited).
            $table->decimal('opening_days', 6, 2)->default(0);
            $table->decimal('entitlement_days', 6, 2)->default(0);
            $table->decimal('earned_days', 6, 2)->default(0);
            $table->decimal('carried_days', 6, 2)->default(0);
            $table->decimal('used_days', 6, 2)->default(0);
            $table->decimal('reserved_days', 6, 2)->default(0);
            $table->decimal('adjustment_days', 6, 2)->default(0);
            $table->decimal('available_days', 6, 2)->default(0);

            $table->timestamps();

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['leave_type_id', 'company_id'])
                ->references(['id', 'company_id'])->on('leave_types')
                ->cascadeOnDelete();

            $table->unique(['company_id', 'employee_id', 'leave_type_id', 'period_year'], 'leave_balance_accounts_unique_period');
            $table->index(['company_id', 'employee_id']);
            // Composite-FK support: leave_balance_entries references (leave_balance_account_id, company_id).
            $table->unique(['id', 'company_id'], 'leave_balance_accounts_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_balance_accounts');
    }
};
