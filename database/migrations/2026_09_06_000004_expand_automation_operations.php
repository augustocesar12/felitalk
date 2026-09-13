<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_webhooks', function (Blueprint $table) {
            $table->string('name')->nullable()->after('organization_id');
            $table->string('environment', 20)->default('production')->after('event_name');
            $table->string('release_status', 20)->default('production')->after('environment');
            $table->string('workflow_version', 50)->nullable()->after('release_status');
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->unsignedInteger('last_response_ms')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 20)->nullable();
        });
        Schema::table('event_deliveries', function (Blueprint $table) {
            $table->unsignedInteger('response_ms')->nullable();
            $table->string('failure_reason', 100)->nullable();
            $table->unsignedBigInteger('retried_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
        });
        Schema::table('integration_applications', function (Blueprint $table) {
            $table->json('allowed_ips')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('secret_rotated_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
        });
        Schema::create('platform_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('automation_webhook_id')->nullable()->constrained()->nullOnDelete();
            $table->string('severity', 20)->default('warning');
            $table->string('type', 80);
            $table->string('title');
            $table->text('message');
            $table->json('metadata')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamps();
            $table->index(['resolved_at', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_alerts');
        Schema::table('integration_applications', fn (Blueprint $table) => $table->dropColumn(['allowed_ips', 'expires_at', 'secret_rotated_at', 'last_used_at']));
        Schema::table('event_deliveries', fn (Blueprint $table) => $table->dropColumn(['response_ms', 'failure_reason', 'retried_by', 'resolved_at']));
        Schema::table('automation_webhooks', fn (Blueprint $table) => $table->dropColumn(['name', 'environment', 'release_status', 'workflow_version', 'consecutive_failures', 'last_http_status', 'last_response_ms', 'last_tested_at', 'last_test_status']));
    }
};
