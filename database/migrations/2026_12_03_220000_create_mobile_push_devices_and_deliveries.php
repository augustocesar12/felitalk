<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_push_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('installation')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('access_token_id')->index();
            $table->text('token');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->index(['organization_id', 'user_id']);
        });
        Schema::create('mobile_push_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->char('event_key', 64);
            $table->char('device_key', 64);
            $table->string('status', 20);
            $table->timestamps();
            $table->unique(['organization_id', 'event_key', 'device_key'], 'mobile_push_delivery_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_push_deliveries');
        Schema::dropIfExists('mobile_push_devices');
    }
};
