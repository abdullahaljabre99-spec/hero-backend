<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * company_id here records the tenant context of the assignment itself
     * (null for a platform-level role assignment). Composite foreign keys
     * to both roles(id, company_id) and users(id, company_id) guarantee at
     * the database level that a company-scoped role can only be assigned
     * within that same company, to a user who is themselves in that same
     * company — the core Phase 3 tenant-isolation invariant.
     */
    public function up(): void
    {
        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'role_id', 'company_id'], 'user_role_company_unique');

            $table->foreign(['role_id', 'company_id'])
                ->references(['id', 'company_id'])
                ->on('roles')
                ->cascadeOnDelete();

            $table->foreign(['user_id', 'company_id'])
                ->references(['id', 'company_id'])
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
    }
};
