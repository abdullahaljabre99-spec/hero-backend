<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * This is a platform-level reference/vocabulary table, not a
     * company-owned one — it defines WHICH kinds of data scope exist
     * (company/branch/department/section/team/employees_under_manager),
     * not who has which scope. Per docs/DECISIONS.md ADR-5 and
     * docs/DATABASE.md §5, this table exists so a future "unit" scope can
     * be added as a data row, not a schema migration.
     *
     * Actually assigning a scope to a user/role belongs to Identity &
     * Authorization (Phase 3), which does not exist yet — this migration
     * intentionally stops at the vocabulary table.
     */
    public function up(): void
    {
        Schema::create('data_scope_types', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_scope_types');
    }
};
