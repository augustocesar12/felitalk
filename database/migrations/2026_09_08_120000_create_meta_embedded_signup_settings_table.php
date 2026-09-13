<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_embedded_signup_settings', function (Blueprint $table) {
            $table->id();
            $table->string('app_id');
            $table->text('app_secret');
            $table->string('configuration_id');
            $table->string('business_id')->nullable();
            $table->text('system_user_token')->nullable();
            $table->text('verify_token');
            $table->string('graph_version', 30)->default('v23.0');
            $table->boolean('is_active')->default(false);
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 30)->nullable();
            $table->text('last_test_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_embedded_signup_settings');
    }
};
