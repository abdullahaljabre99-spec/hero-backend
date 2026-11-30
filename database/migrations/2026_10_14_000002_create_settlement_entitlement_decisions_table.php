<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One recorded decision per (final settlement, entitlement code): "included" (a manual settlement line
 * tagged with the code carries the amount) or "not_applicable" (with a reason). Who decided and when is
 * kept. An undecided code is never read as zero — it blocks the settlement instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlement_entitlement_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('final_settlement_id');
            $table->string('code', 60);
            $table->string('outcome', 20); // included | not_applicable
            $table->text('reason')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();

            $table->unique(['final_settlement_id', 'code'], 'sed_settlement_code_unique');
            $table->foreign(['final_settlement_id', 'company_id'], 'sed_settlement_fk')
                ->references(['id', 'company_id'])->on('final_settlements')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_entitlement_decisions');
    }
};
