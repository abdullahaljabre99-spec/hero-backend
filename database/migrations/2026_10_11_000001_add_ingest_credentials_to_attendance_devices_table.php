<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-device push credential for the generic ingestion endpoint (middleware software / device gateway).
 * Only a SHA-256 hash of the token is stored; the plain token is shown once when issued.
 * Additive and nullable: devices already in the database keep working (manual entry / pull connectors).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->string('ingest_token_hash', 64)->nullable()->unique('attendance_devices_ingest_token_hash_unique');
            $table->timestamp('ingest_token_issued_at')->nullable();
            $table->timestamp('last_ingest_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->dropUnique('attendance_devices_ingest_token_hash_unique');
            $table->dropColumn(['ingest_token_hash', 'ingest_token_issued_at', 'last_ingest_at']);
        });
    }
};
