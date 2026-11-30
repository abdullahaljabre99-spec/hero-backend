<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `source_operation_id` (Phase 5) was deliberately an untyped reference
 * because only one source existed. Phase 12 adds two more (promotion,
 * transfer request), so ids would collide without a type. Additive and
 * nullable: existing rows/behaviour are unchanged (ADR-37).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_organization_histories', function (Blueprint $table) {
            $table->string('source_operation_type', 50)->nullable()->after('source_operation_id');
            $table->index(['source_operation_type', 'source_operation_id'], 'emp_org_hist_source_operation_index');
        });
    }

    public function down(): void
    {
        Schema::table('employee_organization_histories', function (Blueprint $table) {
            $table->dropIndex('emp_org_hist_source_operation_index');
            $table->dropColumn('source_operation_type');
        });
    }
};
