<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 16 — append-only audit trail (docs/ARCHITECTURE.md §14). Introduced for the security-sensitive
 * Identity & Access operations (role permission changes, role assignment); other domains keep their
 * own history tables and can adopt this one without schema changes.
 *
 * Single-column FKs only: company_id / actor_user_id are nullable, so SET NULL is valid on MySQL and
 * a deleted company or user never erases the trail's other facts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('operation', 100);
            $table->string('entity_type', 100);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('result', 20)->default('success');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'created_at'], 'audit_logs_company_created_idx');
            $table->index(['entity_type', 'entity_id'], 'audit_logs_entity_idx');
            $table->index(['operation', 'created_at'], 'audit_logs_operation_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
