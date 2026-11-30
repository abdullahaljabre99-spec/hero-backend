<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('status')->default('active');
            $table->timestamps();

            // Composite unique key on (id, ...) is not needed on the tenant
            // root itself — companies has no parent to be constrained
            // against. Child organization tables (branches, departments,
            // etc.) are the ones that add a unique (company_id, id) pair so
            // THEY can be referenced by composite foreign keys further down
            // the hierarchy. See create_branches_table and onward.
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
