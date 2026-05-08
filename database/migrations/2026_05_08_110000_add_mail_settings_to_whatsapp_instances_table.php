<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->boolean('mail_notifications_enabled')->default(false)->after('is_active');
            $table->string('mail_from_name')->nullable()->after('mail_notifications_enabled');
            $table->string('mail_from_address')->nullable()->after('mail_from_name');
            $table->string('mail_host')->nullable()->after('mail_from_address');
            $table->unsignedSmallInteger('mail_port')->nullable()->after('mail_host');
            $table->string('mail_scheme', 20)->nullable()->after('mail_port');
            $table->text('mail_username')->nullable()->after('mail_scheme');
            $table->text('mail_password')->nullable()->after('mail_username');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->dropColumn([
                'mail_notifications_enabled',
                'mail_from_name',
                'mail_from_address',
                'mail_host',
                'mail_port',
                'mail_scheme',
                'mail_username',
                'mail_password',
            ]);
        });
    }
};
