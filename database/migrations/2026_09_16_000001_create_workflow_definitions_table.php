<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The company-configurable, versioned workflow structure. operation_type
     * is an opaque string identifier owned by future business modules
     * (e.g. 'leave_request') — the engine never branches on its value.
     */
    public function up(): void
    {
        Schema::create('workflow_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('operation_type');
            $table->string('name');
            $table->unsignedInteger('version')->default(1);
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->unique(['company_id', 'operation_type', 'version']);
            $table->index(['company_id', 'operation_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_definitions');
    }
};
