<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('provider', 180)->nullable();
            $table->string('category', 100)->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->decimal('hours', 8, 2)->default(0);
            $table->decimal('cost', 12, 2)->nullable();
            $table->string('status', 20)->default('planned');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_programs');
    }
};
