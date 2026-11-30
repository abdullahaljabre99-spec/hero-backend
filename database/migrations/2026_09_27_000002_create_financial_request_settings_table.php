<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/MODULES.md §22 / docs/CLAUDE.md §25: eligibility is company-policy
 * driven, one row per company (ADR-7/12 pattern, mirroring
 * payroll_settings/overtime_rules). Every check is opt-in via a nullable/
 * boolean column — a null threshold means "not enforced". In particular
 * `block_if_active_liability` defaults to false: "existing liability
 * blocks a new loan" is explicitly NOT a universal HERO rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_request_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();

            $table->boolean('require_active_employment')->default(true);
            $table->unsignedInteger('minimum_service_months')->nullable();
            $table->decimal('minimum_amount', 14, 2)->nullable();
            $table->decimal('maximum_amount', 14, 2)->nullable();
            $table->boolean('block_if_active_liability')->default(false);
            $table->unsignedInteger('max_open_requests')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_request_settings');
    }
};
