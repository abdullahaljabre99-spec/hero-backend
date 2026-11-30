<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §20 "Leave configuration / leave_types".
 *
 * Company-defined leave type. Soft-deletable per ADR-6 / DATABASE.md §44:
 * leave_types is explicitly listed as a reference/configuration table where
 * deactivation is a legitimate lifecycle state (a deactivated type must stay
 * resolvable for historical leave_requests/leave_balance rows that reference it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();

            // Configurable rules — MODULES.md §15 "Configurable rules"
            $table->boolean('is_paid')->default(true);
            $table->boolean('deducts_balance')->default(true);

            // Entitlement / accrual — DATABASE.md §20
            $table->decimal('annual_entitlement_days', 6, 2)->default(0);
            $table->string('accrual_method')->default('annual_grant'); // annual_grant | monthly_accrual
            $table->string('carryover_rule')->default('none'); // none | full | capped
            $table->decimal('carryover_max_days', 6, 2)->nullable();
            $table->decimal('minimum_request_days', 4, 2)->default(0.5);
            $table->decimal('maximum_request_days', 6, 2)->nullable();

            $table->boolean('half_day_allowed')->default(true);
            $table->boolean('attachment_required')->default(false);
            $table->boolean('allowed_during_probation')->default(false);

            // Employee category eligibility — kept as a simple JSON allow-list of
            // employment_type/category codes; evaluated, never joined/queried on
            // (same documented exception ADR-16 already applies to workflow condition JSON).
            $table->json('eligible_employee_categories')->nullable();

            // Workflow reference — which workflow_definitions operation type drives approval.
            $table->string('workflow_operation_code')->default('leave_request');

            // Payroll / attendance impact configuration — MODULES.md §15
            $table->boolean('affects_payroll')->default(true);
            $table->boolean('affects_attendance')->default(true);

            $table->string('renewal_behavior')->default('calendar_year'); // calendar_year | anniversary
            $table->string('status')->default('active'); // active | inactive

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
            // Composite-FK support: children reference (leave_type_id, company_id).
            $table->unique(['id', 'company_id'], 'leave_types_id_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_types');
    }
};
