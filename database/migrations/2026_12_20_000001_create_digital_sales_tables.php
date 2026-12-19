<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_knowledge_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('question');
            $table->text('answer');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('digital_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_cents');
            $table->string('storage_disk', 40);
            $table->string('storage_path');
            $table->unsignedBigInteger('size_bytes');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'is_active']);
        });
        Schema::create('digital_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('integration_key', 64)->nullable();
            $table->string('request_fingerprint', 64)->nullable();
            $table->string('buyer_name');
            $table->string('buyer_email');
            $table->string('buyer_phone', 32)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('pending');
            $table->unsignedBigInteger('total_cents');
            $table->foreignId('payment_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('payment_provider', 30)->nullable();
            $table->string('provider_payment_id')->nullable()->unique();
            $table->text('payment_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('access_email_sent_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
            $table->unique(['organization_id', 'integration_key']);
        });
        Schema::create('digital_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('digital_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('digital_product_id')->constrained()->cascadeOnDelete();
            $table->string('product_name');
            $table->unsignedBigInteger('price_cents');
            $table->timestamps();
            $table->unique(['digital_order_id', 'digital_product_id']);
        });
        Schema::create('digital_portal_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('buyer_email');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
        Schema::create('digital_access_grants', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('digital_product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('digital_order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('buyer_email');
            $table->string('source', 30);
            $table->text('reason')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['digital_order_id', 'digital_product_id']);
            $table->index(['organization_id', 'buyer_email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_access_grants');
        Schema::dropIfExists('digital_order_items');
        Schema::dropIfExists('digital_orders');
        Schema::dropIfExists('digital_portal_tokens');
        Schema::dropIfExists('digital_products');
        Schema::dropIfExists('digital_knowledge_entries');
    }
};
