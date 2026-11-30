<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Printers that receive punch receipts. A printer may be bound to one device, to a branch, or be the
 * company default; the target for a punch is resolved device -> branch -> company default.
 * Composite (id, company_id) foreign keys keep every reference inside one company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_printers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('device_id')->nullable();

            $table->string('name');
            $table->string('code');
            $table->string('driver', 50);
            $table->json('connection');
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_default')->default(false);
            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);

            $table->foreign(['branch_id', 'company_id'], 'ap_branch_company_fk')
                ->references(['id', 'company_id'])->on('branches')
                ->restrictOnDelete();
            $table->foreign(['device_id', 'company_id'], 'ap_device_company_fk')
                ->references(['id', 'company_id'])->on('attendance_devices')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_printers');
    }
};
