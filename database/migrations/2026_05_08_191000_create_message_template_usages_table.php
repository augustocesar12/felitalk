<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_template_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_template_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_message_id')->nullable()->constrained('conversation_messages')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 20);
            $table->string('purpose', 120)->nullable();
            $table->string('recipient')->nullable();
            $table->string('status', 40)->default('sent');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'channel', 'purpose']);
            $table->index(['message_template_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_template_usages');
    }
};
