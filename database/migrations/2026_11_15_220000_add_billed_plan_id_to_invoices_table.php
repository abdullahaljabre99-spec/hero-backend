<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('billed_plan_id')->nullable();
            $table->index('billed_plan_id', 'invoices_billed_plan_idx');
            $table->foreign('billed_plan_id', 'invoices_billed_plan_fk')
                ->references('id')
                ->on('plans')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign('invoices_billed_plan_fk');
            $table->dropIndex('invoices_billed_plan_idx');
            $table->dropColumn('billed_plan_id');
        });
    }
};
