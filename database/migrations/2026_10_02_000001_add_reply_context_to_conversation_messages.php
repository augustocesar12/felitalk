<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->foreignId('reply_to_message_id')
                ->nullable()
                ->after('external_message_id')
                ->constrained('conversation_messages')
                ->nullOnDelete();
            $table->string('reply_to_external_message_id')
                ->nullable()
                ->after('reply_to_message_id');

            $table->index(
                ['organization_id', 'whatsapp_instance_id', 'reply_to_external_message_id'],
                'conv_msg_reply_external_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropIndex('conv_msg_reply_external_idx');
            $table->dropConstrainedForeignId('reply_to_message_id');
            $table->dropColumn('reply_to_external_message_id');
        });
    }
};
