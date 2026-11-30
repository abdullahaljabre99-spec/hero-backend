<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('pending_plan_id')->nullable();
            $table->timestamp('plan_change_effective_at')->nullable();

            $table->foreign('pending_plan_id', 'subscriptions_pending_plan_fk')
                ->references('id')
                ->on('plans')
                ->restrictOnDelete();

            $table->index(
                'plan_change_effective_at',
                'subscriptions_plan_change_effective_at_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropForeign('subscriptions_pending_plan_fk');
            $table->dropIndex('subscriptions_plan_change_effective_at_idx');
            $table->dropColumn(['pending_plan_id', 'plan_change_effective_at']);
        });
    }
};
