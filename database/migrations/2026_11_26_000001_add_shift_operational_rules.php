<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->decimal('planned_hours', 4, 2)->default(8);
            $table->unsignedSmallInteger('overtime_start_minutes')->default(0);
            $table->json('night_rules')->nullable();
            $table->json('overtime_rules')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn([
                'planned_hours',
                'overtime_start_minutes',
                'night_rules',
                'overtime_rules',
            ]);
        });
    }
};
