<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 (ADR-39). Company-defined configuration for Termination & Final
 * Settlement. Nothing here is a closed enum: reasons, clearance items,
 * payable leave types and the advance/loan/liability classification are all
 * per-company data, and every blocking policy is opt-in (default off).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('termination_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code');
            $table->string('name');
            // Employment status applied on successful close (company decides: terminated|resigned|inactive).
            $table->string('final_employee_status')->default('terminated');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);
        });

        Schema::create('termination_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // Opt-in policy (docs/CLAUDE.md "Opt-in over universal"): default = not enforced.
            $table->boolean('block_on_outstanding_liabilities')->default(false);
            $table->timestamps();
        });

        Schema::create('clearance_item_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code');
            $table->string('name');
            $table->string('category')->nullable();
            // A required item blocks closure until cleared/waived/not-applicable/deducted.
            $table->boolean('is_required')->default(false);
            $table->unsignedBigInteger('required_document_type_id')->nullable();
            $table->foreignId('default_responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            $table->foreign(['required_document_type_id', 'company_id'], 'cid_document_type_fk')
                ->references(['id', 'company_id'])->on('document_types')
                ->restrictOnDelete();
        });

        Schema::create('termination_leave_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('leave_type_id');
            $table->timestamps();

            $table->unique(['company_id', 'leave_type_id']);
            $table->foreign(['leave_type_id', 'company_id'], 'tlr_leave_type_fk')
                ->references(['id', 'company_id'])->on('leave_types')
                ->cascadeOnDelete();
        });

        Schema::create('termination_liability_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('financial_request_type_id');
            $table->string('category'); // advance | loan | liability
            $table->timestamps();

            $table->unique(['company_id', 'financial_request_type_id'], 'tlc_company_type_unique');
            $table->foreign(['financial_request_type_id', 'company_id'], 'tlc_type_fk')
                ->references(['id', 'company_id'])->on('financial_request_types')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('termination_liability_categories');
        Schema::dropIfExists('termination_leave_rules');
        Schema::dropIfExists('clearance_item_definitions');
        Schema::dropIfExists('termination_settings');
        Schema::dropIfExists('termination_reasons');
    }
};
