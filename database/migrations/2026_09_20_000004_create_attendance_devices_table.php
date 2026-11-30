<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/DATABASE.md §14. Statuses per the spec: Active, Inactive,
     * Stopped, Needs Review.
     */
    public function up(): void
    {
        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('branch_id')->nullable();

            $table->string('name');
            $table->string('code');
            $table->string('location')->nullable();

            // device_type / verification_method are free-form strings,
            // not a closed enum: docs/CLAUDE.md §11 lists fingerprint,
            // face recognition, card, PIN, manual entry, employee app as
            // EXAMPLES ("may include"), and §17/§49 explicitly forbid
            // coupling core domain code to one vendor's fixed taxonomy.
            $table->string('device_type')->nullable();
            $table->string('verification_method')->nullable();

            $table->string('status')->default('active'); // active|inactive|stopped|needs_review
            $table->timestamp('added_at')->nullable();
            $table->text('notes')->nullable();

            // Integration/connector metadata (docs/DATABASE.md §14:
            // "Additional integration metadata may be added for
            // connector configuration"). Generic JSON, never
            // vendor-typed columns, per the same
            // no-vendor-coupling rule.
            $table->json('integration_config')->nullable();

            $table->timestamps();
            // Reference/config data — deactivation is a legitimate
            // lifecycle state (ADR-6).
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            $table->foreign(['branch_id', 'company_id'])
                ->references(['id', 'company_id'])->on('branches')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_devices');
    }
};
