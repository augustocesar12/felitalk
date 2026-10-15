<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->string('outbound_source', 32)->nullable()->after('sender_type');
            $table->string('outbound_purpose', 32)->nullable()->after('outbound_source');
            $table->string('outbound_priority', 16)->nullable()->after('outbound_purpose');
            $table->string('governor_status', 32)->nullable()->after('status');
            $table->string('governor_reason_code', 64)->nullable()->after('governor_status');
            $table->string('governor_policy_version', 64)->nullable()->after('governor_reason_code');
            $table->timestamp('governed_at')->nullable()->after('governor_policy_version');
            $table->index(
                ['organization_id', 'conversation_id', 'governor_status'],
                'conv_msg_governor_status_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropIndex('conv_msg_governor_status_idx');
            $table->dropColumn([
                'outbound_source',
                'outbound_purpose',
                'outbound_priority',
                'governor_status',
                'governor_reason_code',
                'governor_policy_version',
                'governed_at',
            ]);
        });
    }
};
