<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Schedule DEFINITIONS (docs/DATABASE.md §13). The specification
     * lists the supported pattern types (Fixed, Variable, Weekly,
     * Monthly, Shifts, Night shifts, No-punch) without defining a
     * detailed per-type configuration schema, so `schedule_type` is a
     * normalized enum-like string and per-type configuration is a
     * generic JSON `config` payload rather than one column per pattern
     * type — this satisfies "normalized schedule definitions... capable
     * of supporting these patterns without forcing one fixed daily
     * structure" without inventing a detailed structure the source does
     * not define. `shift_id` is populated only for the "shift" type and
     * is nullable for the others.
     */
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('name');
            $table->string('code');
            $table->string('schedule_type'); // fixed|variable|weekly|monthly|shift|no_punch

            $table->unsignedBigInteger('shift_id')->nullable();
            $table->json('config')->nullable();

            $table->string('status')->default('active');

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            $table->foreign(['shift_id', 'company_id'])
                ->references(['id', 'company_id'])->on('shifts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_schedules');
    }
};
