<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('client_id')->unique();
            $table->string('secret_hash', 64);
            $table->json('allowed_origins');
            $table->json('permissions');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('integration_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('external_user_id', 150);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['integration_application_id', 'external_user_id'], 'integration_identity_external_unique');
        });
        Schema::create('embedded_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_identity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('parent_origin');
            $table->json('context')->nullable();
            $table->timestamp('exchange_expires_at');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('embedded_sessions');
        Schema::dropIfExists('integration_identities');
        Schema::dropIfExists('integration_applications');
    }
};
