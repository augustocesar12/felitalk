<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_registrations', function (Blueprint $table) {
            $table->id();
            $table->uuid('managed_app_uuid')->unique();
            $table->string('app_slug')->unique();
            $table->string('client_id')->unique();
            $table->text('client_secret');
            $table->text('webhook_secret');
            $table->string('registration_status', 32)->default('awaiting_registration')->index();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_provisioning_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('event_type', 80);
            $table->string('payload_hash', 64);
            $table->string('status', 32)->default('processing');
            $table->json('response')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('provisioning_status', 32)->default('legacy_provisioned')->after('licensing_status')->index();
            $table->string('erpro_customer_external_id', 100)->nullable()->after('licensing_external_id');
            $table->string('erpro_license_id', 100)->nullable()->after('erpro_customer_external_id');
            $table->uuid('provisioning_event_id')->nullable()->after('erpro_license_id');
            $table->unique('erpro_customer_external_id');
            $table->unique('provisioning_event_id');
        });

        DB::table('organizations')->whereNull('provisioning_status')->update(['provisioning_status' => 'legacy_provisioned']);
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropUnique(['erpro_customer_external_id']);
            $table->dropUnique(['provisioning_event_id']);
            $table->dropColumn(['provisioning_status', 'erpro_customer_external_id', 'erpro_license_id', 'provisioning_event_id']);
        });
        Schema::dropIfExists('platform_provisioning_events');
        Schema::dropIfExists('platform_registrations');
    }
};
