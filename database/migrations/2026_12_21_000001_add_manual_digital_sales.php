<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_orders', function (Blueprint $table) {
            $table->string('buyer_email')->nullable()->change();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('payment_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('manual_payment_reference', 255)->nullable();
            $table->foreignId('access_message_id')->nullable()->constrained('conversation_messages')->nullOnDelete();
        });
        Schema::table('digital_access_grants', function (Blueprint $table) {
            $table->string('buyer_email')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('digital_orders')->whereNull('buyer_email')->exists()
            || DB::table('digital_access_grants')->whereNull('buyer_email')->exists()) {
            throw new RuntimeException('Existem vendas sem e-mail. Preserve os dados antes de reverter.');
        }
        Schema::table('digital_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contact_id');
            $table->dropConstrainedForeignId('payment_confirmed_by');
            $table->dropConstrainedForeignId('access_message_id');
            $table->dropColumn('manual_payment_reference');
            $table->string('buyer_email')->nullable(false)->change();
        });
        Schema::table('digital_access_grants', function (Blueprint $table) {
            $table->string('buyer_email')->nullable(false)->change();
        });
    }
};
