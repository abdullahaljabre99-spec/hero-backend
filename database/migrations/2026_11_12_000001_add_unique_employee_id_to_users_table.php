<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicateEmployeeIds = DB::table('users')
            ->select('employee_id')
            ->whereNotNull('employee_id')
            ->groupBy('employee_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('employee_id')
            ->map(fn ($employeeId) => (int) $employeeId)
            ->all();

        if ($duplicateEmployeeIds !== []) {
            throw new \RuntimeException(
                'Cannot add users.employee_id uniqueness: duplicate non-null employee IDs exist: '
                .implode(', ', $duplicateEmployeeIds)
                .'. Resolve these links manually before retrying the migration.'
            );
        }

        Schema::table('users', function (Blueprint $table) {
            $table->unique('employee_id', 'users_employee_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_employee_id_unique');
        });
    }
};
