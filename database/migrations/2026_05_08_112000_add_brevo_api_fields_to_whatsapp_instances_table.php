<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->string('mail_transport', 20)->default('smtp')->after('mail_notifications_enabled');
            $table->text('mail_api_key')->nullable()->after('mail_password');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->dropColumn([
                'mail_transport',
                'mail_api_key',
            ]);
        });
    }
};
