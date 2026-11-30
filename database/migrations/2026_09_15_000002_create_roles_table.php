<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            // Nullable: platform-level roles (e.g. HERO Platform Admin)
            // have no owning company, per docs/DATABASE.md §5.
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('code');
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            // Per-company uniqueness for company-owned roles is enforced
            // at the validation layer (see StoreRoleRequest) because a
            // portable DB-level partial-unique-index for "only when
            // company_id IS NOT NULL" is not consistent across MySQL and
            // the sqlite test database.
            $table->index(['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
