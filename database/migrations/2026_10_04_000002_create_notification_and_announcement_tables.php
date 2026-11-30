<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (ADR-9, ADR-46). Channel-agnostic notifications: `user_notifications`
 * is the notification itself (recipient, source, message, read state) and is the
 * in-app channel's storage. It is deliberately NOT named `notifications`: that
 * name is reserved by the framework's Notifiable trait (different schema).
 * Announcements are kept separate from workflow notifications so the message
 * and its audience stay auditable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('recipient_user_id');

            $table->string('event_type');
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            // Idempotency: one notification per recipient per business event.
            $table->string('dedupe_key')->nullable();

            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['recipient_user_id', 'dedupe_key'], 'user_notifications_dedupe');
            $table->index(['recipient_user_id', 'read_at']);
            $table->index(['company_id', 'event_type']);

            $table->foreign(['recipient_user_id', 'company_id'], 'un_recipient_fk')
                ->references(['id', 'company_id'])->on('users')
                ->cascadeOnDelete();
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('title');
            $table->text('body');
            $table->string('audience_type'); // all|selected
            $table->unsignedInteger('recipient_count')->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'published_at']);
        });

        // One row per selected target; exactly one target column is set.
        Schema::create('announcement_audiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('announcement_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('section_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->timestamps();

            $table->index(['announcement_id']);

            $table->foreign(['announcement_id', 'company_id'], 'aa_announcement_fk')
                ->references(['id', 'company_id'])->on('announcements')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'company_id'], 'aa_branch_fk')
                ->references(['id', 'company_id'])->on('branches')
                ->restrictOnDelete();
            $table->foreign(['department_id', 'company_id'], 'aa_department_fk')
                ->references(['id', 'company_id'])->on('departments')
                ->restrictOnDelete();
            $table->foreign(['section_id', 'company_id'], 'aa_section_fk')
                ->references(['id', 'company_id'])->on('sections')
                ->restrictOnDelete();
            $table->foreign(['employee_id', 'company_id'], 'aa_employee_fk')
                ->references(['id', 'company_id'])->on('employees')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_audiences');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('user_notifications');
    }
};
