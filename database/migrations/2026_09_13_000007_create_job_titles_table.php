<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Technical naming note: docs/DATABASE.md §4 calls this entity "jobs",
     * but Laravel's own queue system already owns a table literally named
     * `jobs` (see 0001_01_01_000002_create_jobs_table.php). To avoid a hard
     * naming collision, the physical table here is `job_titles`. The
     * business/domain concept is unchanged — the Eloquent model is still
     * `App\Domain\Organization\Models\Job` and maps explicitly to this
     * table via `protected $table = 'job_titles';`.
     */
    public function up(): void
    {
        Schema::create('job_titles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            // Nullable: docs/DATABASE.md §4 says "organizational reference
            // as applicable" for jobs — some companies define a company-wide
            // job/title catalog not pinned to one specific unit.
            $table->foreignId('unit_id')->nullable();

            $table->string('title');
            $table->string('code');

            // Nullable: docs/DATABASE.md §4 says "level fields if the
            // company uses levels" — not every company uses job levels.
            $table->string('level')->nullable();

            $table->string('status')->default('active');

            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            $table->foreign(['unit_id', 'company_id'])
                ->references(['id', 'company_id'])
                ->on('units')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_titles');
    }
};
