<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_billing_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->default('pagbank');
            $table->string('environment')->default('sandbox');
            $table->string('base_url');
            $table->text('api_token');
            $table->text('webhook_secret');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::create('billing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedInteger('amount');
            $table->string('interval')->default('monthly');
            $table->json('features')->nullable();
            $table->json('limits')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('organization_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('billing_plan_id')->constrained()->restrictOnDelete();
            $table->string('status')->default('pending');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('grace_until')->nullable();
            $table->boolean('auto_renew')->default(true);
            $table->timestamps();
        });

        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_subscription_id')->constrained()->cascadeOnDelete();
            $table->string('number')->unique();
            $table->string('status')->default('processing');
            $table->unsignedInteger('amount');
            $table->string('currency', 3)->default('BRL');
            $table->date('period_start');
            $table->date('period_end');
            $table->timestamp('due_at');
            $table->timestamp('paid_at')->nullable();
            $table->string('provider')->default('pagbank');
            $table->string('provider_payment_id')->nullable()->index();
            $table->string('external_reference')->unique();
            $table->text('pix_copy_paste')->nullable();
            $table->string('payment_token_hash', 64)->unique();
            $table->json('provider_payload')->nullable();
            $table->timestamps();
            $table->unique(['organization_subscription_id', 'period_start'], 'subscription_invoice_period_unique');
        });

        $timestamp = now();
        DB::table('billing_plans')->insert([
            ['name' => 'Essencial', 'slug' => 'essential', 'amount' => 34900, 'interval' => 'monthly', 'features' => json_encode(['conversations', 'contacts', 'crm']), 'limits' => json_encode(['users' => 5, 'channels' => 1]), 'is_active' => true, 'created_at' => $timestamp, 'updated_at' => $timestamp],
            ['name' => 'Pro', 'slug' => 'pro', 'amount' => 79900, 'interval' => 'monthly', 'features' => json_encode(['reports_advanced', 'audit', 'department_hierarchy']), 'limits' => json_encode(['users' => 15, 'channels' => 3]), 'is_active' => true, 'created_at' => $timestamp, 'updated_at' => $timestamp],
            ['name' => 'Automation', 'slug' => 'automation', 'amount' => 149000, 'interval' => 'monthly', 'features' => json_encode(['automation_advanced', 'api']), 'limits' => json_encode(['users' => 15, 'channels' => 3, 'automation_events' => 10000, 'workflows' => 3]), 'is_active' => true, 'created_at' => $timestamp, 'updated_at' => $timestamp],
            ['name' => 'Enterprise', 'slug' => 'enterprise', 'amount' => 299000, 'interval' => 'monthly', 'features' => json_encode(['automation_advanced', 'api', 'sla']), 'limits' => json_encode([]), 'is_active' => true, 'created_at' => $timestamp, 'updated_at' => $timestamp],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
        Schema::dropIfExists('organization_subscriptions');
        Schema::dropIfExists('billing_plans');
        Schema::dropIfExists('platform_billing_settings');
    }
};
