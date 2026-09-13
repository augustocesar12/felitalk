<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->string('remote_instance_id')->nullable()->after('instance_key');
            $table->text('provisioning_error')->nullable()->after('status');
            $table->timestamp('pairing_expires_at')->nullable()->after('last_connected_at');

            $table->index(['provider', 'remote_instance_id']);
        });

        // Contas anteriores ao cadastro publico ja eram administradas internamente.
        DB::table('users')->whereNull('email_verified_at')->update([
            'email_verified_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->dropIndex(['provider', 'remote_instance_id']);
            $table->dropColumn(['remote_instance_id', 'provisioning_error', 'pairing_expires_at']);
        });
    }
};
