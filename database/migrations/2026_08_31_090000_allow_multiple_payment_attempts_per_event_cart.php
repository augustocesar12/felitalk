<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->dropUnique(['event_cart_id']);
            $table->index('event_cart_id');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->dropIndex(['event_cart_id']);
            $table->unique('event_cart_id');
        });
    }
};
