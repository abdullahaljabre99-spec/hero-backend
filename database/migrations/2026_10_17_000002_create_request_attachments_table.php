<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F-11 — server-controlled attachments for HR requests. Purely additive: existing tables and their
 * legacy free-text `attachment_path` / `attachment_reference` columns are untouched, and legacy
 * values are never treated as verified uploads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            // The employee the document belongs to (owner), when the uploader acts for one.
            $table->foreignId('owner_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            // Set when the upload is claimed by a request; NULL = uploaded but not yet attached.
            $table->string('attachable_type')->nullable();
            $table->unsignedBigInteger('attachable_id')->nullable();
            $table->timestamp('attached_at')->nullable();
            $table->string('disk', 40);
            $table->string('storage_key', 255)->unique(); // server-generated; never exposed by the API
            $table->string('original_name', 255);          // display only; never used as a path
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamps();

            $table->index(
            ['company_id', 'attachable_type', 'attachable_id'],
            'req_attach_company_attachable_idx'
        );
            $table->index(
            ['company_id', 'uploaded_by_user_id'],
            'req_attach_company_uploader_idx'
        );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_attachments');
    }
};
