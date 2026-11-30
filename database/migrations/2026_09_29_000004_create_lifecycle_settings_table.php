<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per company (ADR-7/12 pattern, mirrors payroll_settings /
 * financial_request_settings). Every value is company policy and
 * nullable/opt-in: no warning period, probation duration or legal rule is
 * hard-coded (docs/CLAUDE.md "Business Rules vs Configuration").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lifecycle_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();

            $table->unsignedInteger('contract_expiry_warning_days')->nullable();
            $table->unsignedInteger('document_expiry_warning_days')->nullable();
            $table->unsignedInteger('probation_warning_days')->nullable();
            $table->unsignedInteger('probation_default_duration_days')->nullable();
            $table->boolean('allow_probation_termination')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lifecycle_settings');
    }
};
