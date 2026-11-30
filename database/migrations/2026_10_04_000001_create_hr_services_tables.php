<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (ADR-44/45). HR Services: a company-defined service catalog and the
 * requests employees submit against it. Catalog items are deactivated, never
 * deleted; a request snapshots the catalog definition it was filed under, so a
 * later catalog edit never rewrites an existing request. Request history is
 * append-only (`service_request_events`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name');
            $table->text('description')->nullable();

            // Company-defined field definitions: [{key,label,type,required,options?}].
            // Configuration only; submitted values live on the request.
            $table->json('fields_schema')->nullable();
            $table->string('attachment_policy')->default('none'); // none|optional|required

            // Organizational owner of the service (routing/filter label, not an authorization rule).
            $table->unsignedBigInteger('responsible_department_id')->nullable();
            // Calendar-hours SLA; NULL = no SLA configured. No working-calendar rule is invented.
            $table->unsignedInteger('sla_hours')->nullable();
            // Nullable by design (ADR-35 precedent): no ApproverResolver exists yet.
            $table->unsignedBigInteger('workflow_definition_id')->nullable();
            $table->boolean('is_active')->default(true);

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'is_active']);

            $table->foreign(['responsible_department_id', 'company_id'], 'sci_department_fk')
                ->references(['id', 'company_id'])->on('departments')
                ->restrictOnDelete();
            $table->foreign(['workflow_definition_id', 'company_id'], 'sci_workflow_definition_fk')
                ->references(['id', 'company_id'])->on('workflow_definitions')
                ->restrictOnDelete();
        });

        Schema::create('service_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('service_catalog_item_id');

            $table->string('status')->default('draft');
            $table->json('submitted_data')->nullable();

            // Snapshots of the catalog definition at creation.
            $table->string('service_name');
            $table->json('fields_snapshot')->nullable();
            $table->string('attachment_policy')->default('none');
            $table->unsignedInteger('sla_hours')->nullable();
            $table->string('attachment_reference')->nullable();

            // Nullable by design (ADR-35 precedent).
            $table->unsignedBigInteger('workflow_instance_id')->nullable();

            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('review_started_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('returned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->text('return_reason')->nullable();
            $table->foreignId('completed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->text('completion_notes')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'service_catalog_item_id']);

            $table->foreign(['employee_id', 'company_id'], 'sr_employee_fk')
                ->references(['id', 'company_id'])->on('employees')
                ->restrictOnDelete();
            $table->foreign(['service_catalog_item_id', 'company_id'], 'sr_catalog_item_fk')
                ->references(['id', 'company_id'])->on('service_catalog_items')
                ->restrictOnDelete();
        });

        Schema::create('service_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('service_request_id');
            $table->string('event_type');
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['service_request_id', 'id']);
            $table->foreign(['service_request_id', 'company_id'], 'sre_request_fk')
                ->references(['id', 'company_id'])->on('service_requests')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_request_events');
        Schema::dropIfExists('service_requests');
        Schema::dropIfExists('service_catalog_items');
    }
};
