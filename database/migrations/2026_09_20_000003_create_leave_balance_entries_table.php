<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §21: "Store movements ... Using entries makes history
 * auditable and avoids silently rewriting balances."
 *
 * Append-only ledger. Never updated or deleted through normal application
 * flow — a mistaken entry is reversed by posting an opposite entry, not by
 * editing history. No soft delete (transactional/audit-bearing, ADR-6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_balance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('leave_balance_account_id');

            // opening | entitlement | earned | carried | used | reserved | released | adjustment
            $table->string('entry_type');
            $table->decimal('amount_days', 6, 2); // signed: positive credits, negative debits

            // Polymorphic-ish reference to the operation that produced this entry
            // (e.g. a leave_requests row on reserve/consume/release, or null for
            // manual adjustment / accrual-run entries).
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            $table->text('reason')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->foreign(['leave_balance_account_id', 'company_id'], 'lbe_account_fk')
                ->references(['id', 'company_id'])->on('leave_balance_accounts')
                ->cascadeOnDelete();

            $table->index(['company_id', 'leave_balance_account_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_balance_entries');
    }
};
