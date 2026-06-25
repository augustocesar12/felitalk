<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('department_payment_products')->nullOnDelete();
            $table->string('provider', 50);
            $table->string('status', 50)->default('pending');
            $table->unsignedBigInteger('amount');
            $table->string('currency', 10)->default('BRL');
            $table->string('product_name')->nullable();
            $table->unsignedBigInteger('unit_amount')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('provider_payment_id')->nullable();
            $table->string('provider_customer_id')->nullable();
            $table->string('external_reference')->nullable();
            $table->text('description')->nullable();
            $table->text('pix_copy_paste')->nullable();
            $table->longText('qr_code_base64')->nullable();
            $table->string('qr_code_storage_disk', 50)->nullable();
            $table->text('qr_code_storage_path')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('payer_snapshot')->nullable();
            $table->json('provider_payload')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'created_at']);
            $table->index(['organization_id', 'department_id', 'status']);
            $table->index(['conversation_id', 'created_at']);
            $table->unique(['provider', 'provider_payment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_payments');
    }
};
