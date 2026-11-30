<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §9 "document_types" — company-configurable (Phase 12).
 * A real per-company table (not an enum) so each company defines its own
 * catalogue. Deactivation via `is_active` (ADR-6 permits it for
 * configuration data); rows are never hard-deleted through the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('code');
            $table->string('name');
            $table->boolean('requires_expiry_date')->default(false);
            $table->unsignedInteger('expiry_warning_days')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_types');
    }
};
