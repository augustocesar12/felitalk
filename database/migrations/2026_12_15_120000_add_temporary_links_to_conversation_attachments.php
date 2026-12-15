<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_attachments', function (Blueprint $table) {
            $table->string('temporary_link_digest', 64)->nullable()->unique('conv_attach_temp_link_digest_unique');
            $table->timestamp('temporary_link_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_attachments', function (Blueprint $table) {
            $table->dropUnique('conv_attach_temp_link_digest_unique');
            $table->dropColumn(['temporary_link_digest', 'temporary_link_expires_at']);
        });
    }
};
