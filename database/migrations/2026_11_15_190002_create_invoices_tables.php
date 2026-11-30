<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('subscription_id');
            $table->string('invoice_number', 50)->unique();
            $table->string('status', 20);
            $table->char('currency', 3);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('total', 14, 2);
            $table->decimal('amount_paid', 14, 2)->default(0);
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'company_id'], 'invoices_id_company_unique');
            $table->index(['company_id', 'status'], 'invoices_company_status_idx');
            $table->index(['subscription_id', 'company_id'], 'invoices_subscription_company_idx');
            $table->index(['status', 'due_at'], 'invoices_status_due_at_idx');

            $table->foreign(['subscription_id', 'company_id'], 'invoices_subscription_company_fk')
                ->references(['id', 'company_id'])
                ->on('subscriptions')
                ->restrictOnDelete();
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->text('description');
            $table->decimal('quantity', 12, 4);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();

            $table->index('invoice_id', 'invoice_lines_invoice_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
    }
};
