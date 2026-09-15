<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_deliveries', function (Blueprint $table) {
            $table->json('attempt_log')->nullable()->after('failure_reason');
            $table->timestamp('replayed_at')->nullable()->after('retried_by');
            $table->string('replay_reason', 500)->nullable()->after('replayed_at');
        });
    }

    public function down(): void
    {
        Schema::table('event_deliveries', fn (Blueprint $table) => $table->dropColumn(['attempt_log', 'replayed_at', 'replay_reason']));
    }
};
