<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/DATABASE.md §31: company-configurable financial request categories
 * (Advance, Loan, Advance Payment, Financial Aid, Other...) — a real
 * table, deliberately NOT a closed PHP/DB enum, so a company can add its
 * own types with no schema change (ADR-32).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_request_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_request_types');
    }
};
