<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive to the existing Phase 1 `users` table.
     *
     * - company_id: nullable — not every user belongs to a company
     *   (platform-level accounts), per docs/DATABASE.md §5.
     * - status: active/inactive, required by Phase 3 §1 ("active/inactive
     *   status") — did not exist on the Phase 1 users table.
     * - employee_id: nullable, deliberately WITHOUT a foreign key. The
     *   `employees` table belongs to Phase 5 (Employee Core) and does not
     *   exist yet. Adding a real FK now would require inventing that
     *   table, which is explicitly out of scope. This column is an
     *   intentionally deferred reference: Phase 5 must add the
     *   `foreign('employee_id')->references('id')->on('employees')`
     *   constraint once that table exists, rather than this migration
     *   guessing its shape.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->nullOnDelete();
            $table->unsignedBigInteger('employee_id')->nullable()->after('company_id');
            $table->string('status')->default('active')->after('employee_id');
        });

        // Composite unique so role/user_role composite foreign keys can
        // reference (id, company_id) here, same pattern as Phase 2's
        // organization tables.
        Schema::table('users', function (Blueprint $table) {
            $table->unique(['id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['id', 'company_id']);
            $table->dropColumn(['employee_id', 'status']);
            $table->dropConstrainedForeignId('company_id');
        });
    }
};
