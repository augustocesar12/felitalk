<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meta_embedded_signup_settings', function (Blueprint $table) {
            $table->string('platform_waba_id', 40)->nullable();
            $table->string('platform_phone_number_id', 40)->nullable();
            $table->string('platform_phone_number', 50)->nullable();
            $table->string('platform_verified_name')->nullable();
            $table->string('platform_quality_rating', 30)->nullable();
            $table->string('platform_code_verification_status', 30)->nullable();
            $table->text('platform_two_step_pin')->nullable();
            $table->timestamp('platform_phone_registered_at')->nullable();
            $table->string('platform_phone_last_status', 30)->nullable();
            $table->text('platform_phone_last_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meta_embedded_signup_settings', function (Blueprint $table) {
            $table->dropColumn([
                'platform_waba_id',
                'platform_phone_number_id',
                'platform_phone_number',
                'platform_verified_name',
                'platform_quality_rating',
                'platform_code_verification_status',
                'platform_two_step_pin',
                'platform_phone_registered_at',
                'platform_phone_last_status',
                'platform_phone_last_message',
            ]);
        });
    }
};
