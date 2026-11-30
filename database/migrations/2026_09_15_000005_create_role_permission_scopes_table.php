<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Attaches data-scope metadata to a role_permission grant, reusing the
     * Phase 2 data_scope_types vocabulary (docs/DECISIONS.md ADR-5) rather
     * than inventing a new/duplicate scope concept.
     *
     * scope_target_id is intentionally untyped/nullable: when null, the
     * grant applies at the scope TYPE level as a whole (e.g. "company"
     * scope needs no target — it IS the company already resolved via
     * tenant context). When set, data_scope_type_id tells the application
     * which table scope_target_id refers to (branch/department/section/
     * team) — no separate polymorphic type column is needed because
     * data_scope_type_id already is that discriminator.
     */
    public function up(): void
    {
        Schema::create('role_permission_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_permission_id')->constrained('role_permissions')->cascadeOnDelete();
            $table->foreignId('data_scope_type_id')->constrained('data_scope_types')->restrictOnDelete();
            $table->unsignedBigInteger('scope_target_id')->nullable();
            $table->timestamps();

            $table->unique(['role_permission_id', 'data_scope_type_id', 'scope_target_id'], 'role_perm_scope_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permission_scopes');
    }
};
