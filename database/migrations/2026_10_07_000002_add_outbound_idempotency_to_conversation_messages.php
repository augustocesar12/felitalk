<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->string('idempotency_key', 128)->nullable()->after('external_message_id');
            $table->string('deduplication_fingerprint', 64)->nullable()->after('idempotency_key');
            $table->unsignedInteger('send_attempts')->default(0)->after('governed_at');
            $table->timestamp('last_send_attempt_at')->nullable()->after('send_attempts');
            $table->unique(
                ['organization_id', 'whatsapp_instance_id', 'idempotency_key'],
                'conv_msg_outbound_idempotency_unique'
            );
            $table->index(
                ['organization_id', 'whatsapp_instance_id', 'deduplication_fingerprint', 'created_at'],
                'conv_msg_dedup_lookup_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropUnique('conv_msg_outbound_idempotency_unique');
            $table->dropIndex('conv_msg_dedup_lookup_idx');
            $table->dropColumn([
                'idempotency_key',
                'deduplication_fingerprint',
                'send_attempts',
                'last_send_attempt_at',
            ]);
        });
    }
};
