<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->foreignId('workflow_definition_id')
                ->nullable()
                ->after('template_id')
                ->constrained('workflow_definitions')
                ->restrictOnDelete();
            $table->foreignId('workflow_instance_id')
                ->nullable()
                ->after('workflow_definition_id')
                ->constrained('workflow_instances')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_instance_id');
            $table->dropConstrainedForeignId('workflow_definition_id');
        });
    }
};
