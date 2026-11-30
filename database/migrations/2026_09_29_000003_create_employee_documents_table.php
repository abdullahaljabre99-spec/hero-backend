<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §9 "employee_documents" (Phase 12). History is
 * preserved by never rewriting identity fields: a changed document
 * number/dates is a NEW row that replaces the old one (`replaced`), so the
 * old row survives. No soft delete (ADR-6). `file_reference` is a plain
 * string reference exactly like `attachment_path` elsewhere (no new
 * storage architecture is introduced).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('document_type_id');

            $table->string('number')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('file_reference')->nullable();

            $table->string('status')->default('active'); // active | expired | replaced
            $table->text('notes')->nullable();

            $table->unsignedBigInteger('replaced_by_document_id')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'status', 'expiry_date']);

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['document_type_id', 'company_id'])
                ->references(['id', 'company_id'])->on('document_types')
                ->restrictOnDelete();

            $table->foreign(['replaced_by_document_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employee_documents')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_documents');
    }
};
