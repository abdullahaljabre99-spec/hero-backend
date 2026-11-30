<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retroactive_adjustments', function (Blueprint $table) {
            $table->unique(
                ['company_id', 'employee_id', 'source_type', 'source_id'],
                'retro_adjustments_source_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('retroactive_adjustments', function (Blueprint $table) {
            $table->dropUnique('retro_adjustments_source_unique');
        });
    }
};
