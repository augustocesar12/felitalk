<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->boolean('payment_enabled')->default(false)->after('show_attendant_name_on_messages');
            $table->string('payment_provider', 50)->nullable()->after('payment_enabled');
            $table->json('payment_settings')->nullable()->after('payment_provider');
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn([
                'payment_enabled',
                'payment_provider',
                'payment_settings',
            ]);
        });
    }
};
