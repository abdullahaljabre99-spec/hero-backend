<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            // Nullable: docs/DATABASE.md §4 lists branch_id as "where
            // applicable" for departments, not mandatory.
            $table->foreignId('branch_id')->nullable();

            $table->string('name');
            $table->string('code');
            $table->string('status')->default('active');

            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            // Composite FK: when branch_id is set, it must belong to the
            // SAME company as this department. If branch_id is NULL, the
            // constraint is simply not checked (standard multi-column FK
            // behavior), so this does not force a branch to be set.
            $table->foreign(['branch_id', 'company_id'])
                ->references(['id', 'company_id'])
                ->on('branches')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
    }
};
