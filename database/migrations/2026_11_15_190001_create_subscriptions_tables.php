<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('status', 20);
            $table->timestamp('starts_at')->useCurrent();
            $table->timestamp('current_period_start')->useCurrent();
            $table->timestamp('current_period_end')->useCurrent();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('grace_period_ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            // Required by invoices' composite foreign key, which enforces tenant consistency.
            $table->unique(['id', 'company_id'], 'subscriptions_id_company_unique');
            $table->index(['company_id', 'status'], 'subscriptions_company_status_idx');
            $table->index(['plan_id', 'status'], 'subscriptions_plan_status_idx');
            $table->index(['status', 'current_period_end'], 'subscriptions_status_period_end_idx');
            $table->index(['status', 'grace_period_ends_at'], 'subscriptions_status_grace_end_idx');
        });

        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->string('event_type', 50);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subscription_id', 'created_at'], 'subscription_events_subscription_created_idx');
            $table->index(['event_type', 'created_at'], 'subscription_events_type_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('subscriptions');
    }
};
