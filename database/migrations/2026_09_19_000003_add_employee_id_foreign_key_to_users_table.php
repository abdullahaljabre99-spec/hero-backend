<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fulfils the deferred FK explicitly called out in
     * 2026_09_15_000001_add_company_id_to_users_table.php's own comment:
     * "Phase 5 must add the foreign('employee_id')->references('id')
     * ->on('employees') constraint once that table exists, rather than
     * this migration guessing its shape."
     *
     * Composite, not single-column: users.company_id is nullable
     * (platform-level accounts, docs/DATABASE.md §5), so a plain
     * employee_id -> employees.id FK would not stop a user's
     * company_id from silently disagreeing with their linked employee's
     * company_id. The composite FK (employee_id, company_id) ->
     * employees(id, company_id) enforces that whenever BOTH columns are
     * set, they must agree — the same "same-company" invariant already
     * used everywhere else in this schema. Per standard multi-column FK
     * behavior (already relied on in create_departments_table.php), the
     * constraint is simply not checked while either column is NULL, so a
     * platform user (company_id null) with no employee link is
     * unaffected. This column-pairing limitation is intentional, not
     * overlooked, and is unchanged from a plain-FK approach in the one
     * case it cannot fully close (employee_id set, company_id left
     * null) — that specific edge case must therefore also be enforced
     * at the application layer (see LinkUserToEmployeeAction, if such a
     * linking action is added by a later phase; Phase 5 itself does not
     * expose an endpoint that sets users.employee_id).
     *
     * This migration does NOT touch users.company_id, users.status, or
     * any other existing column — additive only, per the "do not alter
     * existing Phase 1-4 database structures" rule.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Column order matches the confirmed convention (local FK
            // column first, then company_id) referencing employees'
            // own (id, company_id) unique index in that same order.
            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['employee_id', 'company_id']);
        });
    }
};
