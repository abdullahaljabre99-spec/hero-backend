<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 14, 2);
            $table->char('currency', 3)->default('SAR');
            $table->string('billing_interval', 20);
            $table->unsignedSmallInteger('billing_interval_count');
            $table->string('status', 20);
            $table->timestamps();
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('feature_key', 100);
            $table->json('feature_value');
            $table->timestamps();

            $table->unique(['plan_id', 'feature_key'], 'plan_features_plan_key_unique');
        });

        Schema::create('plan_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('metric_key', 100);
            // A missing row means unconfigured; NULL means explicitly unlimited.
            $table->unsignedBigInteger('limit_value')->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'metric_key'], 'plan_limits_plan_metric_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_limits');
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('plans');
    }
};
