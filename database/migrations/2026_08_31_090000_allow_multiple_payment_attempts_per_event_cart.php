<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->dropForeign(['event_cart_id']);
            $table->dropUnique(['event_cart_id']);
            $table->index('event_cart_id');
            $table->foreign('event_cart_id')->references('id')->on('event_carts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->dropForeign(['event_cart_id']);
            $table->dropIndex(['event_cart_id']);
            $table->unique('event_cart_id');
            $table->foreign('event_cart_id')->references('id')->on('event_carts')->nullOnDelete();
        });
    }
};
