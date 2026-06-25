<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->json('items_snapshot')->nullable()->after('payer_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->dropColumn('items_snapshot');
        });
    }
};
