<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            $table->json('tenure_entitlement_rules')->nullable();
            $table->boolean('hourly_allowed')->default(false);
            $table->decimal('hours_per_day', 4, 2)->default(8);
        });

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->string('request_unit')->default('days');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->decimal('duration_hours', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['request_unit', 'start_time', 'end_time', 'duration_hours']);
        });

        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn(['tenure_entitlement_rules', 'hourly_allowed', 'hours_per_day']);
        });
    }
};
