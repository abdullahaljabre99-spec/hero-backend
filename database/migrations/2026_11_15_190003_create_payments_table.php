<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->string('payment_method', 50);
            $table->string('reference', 255)->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['invoice_id', 'company_id'], 'payments_invoice_company_idx');
            $table->index(['company_id', 'status'], 'payments_company_status_idx');
            $table->index(['status', 'paid_at'], 'payments_status_paid_at_idx');

            $table->foreign(['invoice_id', 'company_id'], 'payments_invoice_company_fk')
                ->references(['id', 'company_id'])
                ->on('invoices')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
