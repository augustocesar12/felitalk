<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_buyer_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('phone', 32);
            $table->foreignId('whatsapp_instance_id')->nullable()->constrained()->nullOnDelete();
            $table->string('password');
            $table->unsignedBigInteger('session_version')->default(1);
            $table->timestamps();
            $table->unique(['organization_id', 'email']);
        });
        Schema::create('digital_buyer_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('digital_buyer_account_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['digital_buyer_account_id', 'created_at']);
        });
        Schema::table('digital_buyer_links', function (Blueprint $table) {
            $table->timestamp('activated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('digital_buyer_links', function (Blueprint $table) {
            $table->dropColumn('activated_at');
        });
        Schema::dropIfExists('digital_buyer_otps');
        Schema::dropIfExists('digital_buyer_accounts');
    }
};
