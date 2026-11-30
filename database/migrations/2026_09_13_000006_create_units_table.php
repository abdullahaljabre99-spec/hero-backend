<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            // Mandatory: docs/DATABASE.md §4 lists section_id plainly for
            // units, matching the approved hierarchy
            // Company -> Branch -> Department -> Section -> Unit -> Job -> Employee
            // (ADR-5 / docs/DECISIONS.md).
            $table->foreignId('section_id');

            $table->string('name');
            $table->string('code');
            $table->string('status')->default('active');

            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            $table->foreign(['section_id', 'company_id'])
                ->references(['id', 'company_id'])
                ->on('sections')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
