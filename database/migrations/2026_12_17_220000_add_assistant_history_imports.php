<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_history_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_workspace_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_channel_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('chat_jid', 100);
            $table->string('upload_path', 500);
            $table->string('state', 32)->default('queued');
            $table->json('result')->nullable();
            $table->timestamps();
        });
        Schema::table('assistant_messages', function (Blueprint $table) {
            $table->foreignId('assistant_history_import_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('historical_at')->nullable();
            $table->text('historical_sender')->nullable();
            $table->text('historical_attachment_name')->nullable();
            $table->index(['organization_id', 'assistant_workspace_id', 'historical_at'], 'assistant_history_scope');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_messages', function (Blueprint $table) {
            $table->dropIndex('assistant_history_scope');
            $table->dropConstrainedForeignId('assistant_history_import_id');
            $table->dropColumn(['historical_at', 'historical_sender', 'historical_attachment_name']);
        });
        Schema::dropIfExists('assistant_history_imports');
    }
};
