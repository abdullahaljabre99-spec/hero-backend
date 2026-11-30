<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §30 "Multi-currency data" / docs/DECISIONS.md ADR-8:
 * the maintained/reference exchange-rate register. Append-only by
 * design (see ExchangeRateService/ExchangeRatePolicy — no update/delete
 * endpoint is exposed) so a historical payroll calculation's captured
 * rate reference is never invalidated by a later correction; a
 * correction is simply a new row with a later effective_date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('source_currency');
            $table->string('target_currency');
            $table->decimal('rate', 18, 6);
            $table->date('effective_date');

            // manual | internal | provider name — configurable, never
            // hard-coded to one external API (docs/CLAUDE.md "Multi-
            // Currency Payroll").
            $table->string('source_reference')->default('manual');

            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'source_currency', 'target_currency', 'effective_date'], 'exchange_rates_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
