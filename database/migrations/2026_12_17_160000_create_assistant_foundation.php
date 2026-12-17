<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_channels', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('organization_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('mode', 16);
            $table->string('name', 100)->unique();
            $table->string('remote_instance_id', 150)->nullable()->unique();
            $table->text('provider_token')->nullable();
            $table->string('bot_jid', 100)->nullable();
            $table->string('status', 32)->default('not_configured');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
        Schema::create('assistant_workspaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('assistant_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('assistant_channel_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_workspace_id')->constrained()->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('assistant_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_channel_id')->constrained()->restrictOnDelete();
            $table->string('chat_jid', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['assistant_channel_id', 'chat_jid']);
        });
        Schema::create('assistant_user_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_channel_id')->constrained()->restrictOnDelete();
            $table->string('sender_jid', 100);
            $table->string('role', 20)->default('participant');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'assistant_channel_id', 'sender_jid'], 'assistant_user_link_unique');
        });
        Schema::create('assistant_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_channel_id')->constrained()->restrictOnDelete();
            $table->string('sender_jid', 100);
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['assistant_channel_id', 'sender_jid']);
        });
        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assistant_workspace_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assistant_channel_id')->constrained()->restrictOnDelete();
            $table->string('event_key', 64)->unique();
            $table->string('provider_message_id', 150);
            $table->string('chat_jid', 100);
            $table->string('sender_jid', 100);
            $table->string('actor_role', 20)->nullable();
            $table->boolean('is_group');
            $table->boolean('mentions_bot');
            $table->text('body')->nullable();
            $table->longText('media')->nullable();
            $table->string('state', 32)->default('received');
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['assistant_messages', 'assistant_sessions', 'assistant_user_links', 'assistant_groups', 'assistant_configurations', 'assistant_workspaces', 'assistant_channels'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
