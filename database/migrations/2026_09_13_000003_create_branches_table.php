<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->string('name');
            $table->string('code');
            $table->string('status')->default('active');

            // Address/location fields, kept minimal and generic per
            // docs/DATABASE.md §4 ("address/location fields as required").
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->string('postal_code')->nullable();

            $table->timestamps();

            // A branch code must be unique within its own company, not
            // globally — same tenant-scoped-uniqueness pattern approved for
            // employee_number (ADR-4), applied consistently to organization
            // reference codes.
            $table->unique(['company_id', 'code']);

            // Composite unique key so child tables (departments) can use a
            // composite foreign key of (company_id, branch_id) against
            // (company_id, id) here, making it impossible at the database
            // level for a department to reference a branch owned by a
            // different company.
            $table->unique(['id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
