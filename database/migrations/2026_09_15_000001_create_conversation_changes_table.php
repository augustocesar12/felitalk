<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // IDs are intentionally not foreign keys: deletion events must retain
            // the identity long enough for offline clients to reconcile removal.
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('change', 80);
            $table->string('correlation_id', 128)->nullable();
            $table->timestamp('provider_received_at')->nullable();
            $table->timestamp('webhook_received_at')->nullable();
            $table->timestamp('message_persisted_at')->nullable();
            $table->timestamp('job_started_at')->nullable();
            $table->timestamp('broadcast_dispatched_at')->nullable();
            $table->timestamp('client_received_at')->nullable();
            $table->timestamp('ui_rendered_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'id']);
            $table->index(['organization_id', 'conversation_id', 'id']);
            $table->index(['correlation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_changes');
    }
};
