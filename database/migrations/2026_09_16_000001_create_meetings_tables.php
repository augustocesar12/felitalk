<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('provider', 40)->default('felimeet');
            $table->string('remote_meeting_id')->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->string('status', 24)->default('creating');
            $table->text('host_url')->nullable();
            $table->text('guest_url')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'remote_meeting_id']);
            $table->unique(['organization_id', 'idempotency_key']);
            $table->index(['organization_id', 'conversation_id', 'status']);
        });

        Schema::create('meeting_webhook_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 128);
            $table->timestamp('created_at');
            $table->unique(['meeting_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_webhook_receipts');
        Schema::dropIfExists('meetings');
    }
};
