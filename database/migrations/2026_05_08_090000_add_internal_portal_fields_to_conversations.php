<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('requester_user_id')
                ->nullable()
                ->after('contact_id')
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('whatsapp_instance_id')
                ->nullable()
                ->change();
        });

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->foreignId('whatsapp_instance_id')
                ->nullable()
                ->change();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requester_user_id');
        });
    }
};
