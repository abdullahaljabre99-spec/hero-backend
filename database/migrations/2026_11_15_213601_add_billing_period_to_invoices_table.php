<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('invoices')->exists()) {
            throw new RuntimeException(
                'Cannot add required invoice period columns while invoices exist. Backfill their billing periods before applying this migration.'
            );
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('period_start')->useCurrent();
            $table->timestamp('period_end')->useCurrent();
            $table->unique(
                ['subscription_id', 'period_start', 'period_end'],
                'invoices_subscription_period_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique('invoices_subscription_period_unique');
            $table->dropColumn(['period_start', 'period_end']);
        });
    }
};
