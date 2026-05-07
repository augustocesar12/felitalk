<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('color', 32)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'slug']);
            $table->index(['organization_id', 'is_default']);
            $table->index(['organization_id', 'is_active', 'sort_order']);
        });

        Schema::create('department_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('attendant');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'department_id', 'user_id']);
            $table->index(['organization_id', 'user_id', 'is_active']);
            $table->index(['department_id', 'role', 'is_active']);
        });

        Schema::create('department_business_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->boolean('is_closed')->default(false);
            $table->timestamps();

            $table->unique(['department_id', 'day_of_week']);
            $table->index(['organization_id', 'day_of_week']);
        });

        Schema::create('user_business_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->boolean('is_unavailable')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'day_of_week']);
            $table->index(['organization_id', 'day_of_week']);
        });

        Schema::create('whatsapp_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('provider')->default('evolution_go');
            $table->string('instance_key');
            $table->string('base_url');
            $table->text('api_key');
            $table->string('phone_number')->nullable();
            $table->string('status')->default('pending');
            $table->json('settings')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'instance_key']);
            $table->index(['organization_id', 'provider', 'status']);
            $table->index(['organization_id', 'is_active']);
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('phone');
            $table->string('email')->nullable();
            $table->string('document')->nullable();
            $table->string('contact_type')->default('unknown');
            $table->string('student_name')->nullable();
            $table->string('relationship')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'phone']);
            $table->index(['organization_id', 'contact_type']);
            $table->index(['organization_id', 'name']);
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('current_department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('waiting');
            $table->string('priority')->default('normal');
            $table->string('subject')->nullable();
            $table->string('origin')->default('whatsapp');
            $table->text('last_message')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('assigned_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->text('ai_summary')->nullable();
            $table->foreignId('ai_suggested_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('ai_intent')->nullable();
            $table->string('ai_sentiment')->nullable();
            $table->boolean('requires_human')->default(true);
            $table->boolean('bot_enabled')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'last_message_at']);
            $table->index(['organization_id', 'current_department_id', 'status']);
            $table->index(['organization_id', 'assigned_user_id', 'status']);
            $table->index(['organization_id', 'contact_id', 'closed_at']);
            $table->index(['priority', 'last_message_at']);
        });

        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_instance_id')->constrained()->cascadeOnDelete();
            $table->string('external_message_id')->nullable();
            $table->string('direction');
            $table->string('sender_type');
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('contact_phone')->nullable();
            $table->string('message_type')->default('text');
            $table->text('body')->nullable();
            $table->text('media_url')->nullable();
            $table->string('media_mime_type')->nullable();
            $table->string('status')->default('pending');
            $table->json('payload')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->boolean('ai_processed')->default(false);
            $table->string('ai_intent')->nullable();
            $table->string('ai_sentiment')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'external_message_id']);
            $table->index(['conversation_id', 'created_at']);
            $table->index(['organization_id', 'direction', 'status']);
            $table->index(['organization_id', 'whatsapp_instance_id']);
        });

        Schema::create('conversation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type');
            $table->text('description')->nullable();
            $table->foreignId('from_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('to_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
            $table->index(['organization_id', 'event_type']);
        });

        Schema::create('quick_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'department_id', 'is_active']);
        });

        Schema::create('automation_webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('event_name');
            $table->text('webhook_url');
            $table->string('secret')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['organization_id', 'event_name', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_webhooks');
        Schema::dropIfExists('quick_replies');
        Schema::dropIfExists('conversation_events');
        Schema::dropIfExists('conversation_messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('contacts');
        Schema::dropIfExists('whatsapp_instances');
        Schema::dropIfExists('user_business_hours');
        Schema::dropIfExists('department_business_hours');
        Schema::dropIfExists('department_user');
        Schema::dropIfExists('departments');
    }
};
