<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id')->nullable()->index();
            $table->string('type');
            $table->string('deduplication_key')->unique();
            $table->json('payload');
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
        Schema::create('event_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_webhook_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestamps();
            $table->unique(['domain_event_id', 'automation_webhook_id']);
        });
        Schema::create('integration_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_application_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 128);
            $table->string('request_hash', 64);
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['integration_application_id', 'idempotency_key'], 'integration_command_key_unique');
        });
        Schema::create('organization_licenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('credentials');
            $table->string('erpro_tenant_id');
            $table->json('snapshot')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_licenses');
        Schema::dropIfExists('integration_commands');
        Schema::dropIfExists('event_deliveries');
        Schema::dropIfExists('domain_events');
    }
};
