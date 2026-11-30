<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/DATABASE.md §19: "Companies may define official holidays and
     * possibly recurring rules." Only concrete, date-based holidays are
     * implemented here — a recurring-rule engine (e.g. "every Eid
     * according to the lunar calendar") is not specified in enough
     * detail to implement without inventing a rule format, so it is
     * deliberately left out rather than guessed. A company adds each
     * occurrence as its own row; this is a real limitation, documented,
     * not a silent gap.
     */
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('branch_id')->nullable();

            $table->string('name');
            $table->date('date');
            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->foreign(['branch_id', 'company_id'])
                ->references(['id', 'company_id'])->on('branches')
                ->restrictOnDelete();

            $table->unique(['company_id', 'branch_id', 'date', 'name']);
            $table->index(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
