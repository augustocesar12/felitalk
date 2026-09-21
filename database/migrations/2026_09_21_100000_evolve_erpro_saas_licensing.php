<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->uuid('licensing_external_id')->nullable()->after('id')->unique();
            $table->string('licensing_status', 40)->default('legacy_local')->after('is_active')->index();
        });

        DB::table('organizations')->orderBy('id')->chunkById(200, function ($organizations): void {
            foreach ($organizations as $organization) {
                $license = DB::table('organization_licenses')->where('organization_id', $organization->id)->first(['snapshot', 'valid_until']);
                $snapshot = $license ? json_decode((string) $license->snapshot, true) : null;
                $hasCurrentGrant = $license
                    && (bool) ($snapshot['valid'] ?? false)
                    && $license->valid_until
                    && now()->lessThanOrEqualTo(Carbon::parse($license->valid_until));
                DB::table('organizations')->where('id', $organization->id)->update([
                    'licensing_external_id' => (string) Str::uuid(),
                    'licensing_status' => ! $license ? 'legacy_local' : ($hasCurrentGrant ? 'licensed' : 'pending_activation'),
                ]);
            }
        });

        Schema::table('organization_licenses', function (Blueprint $table) {
            $table->string('deployment_type', 40)->default('dedicated_installation')->after('erpro_tenant_id')->index();
            $table->unsignedBigInteger('erpro_license_id')->nullable()->after('deployment_type');
            $table->string('status', 50)->default('pending')->after('snapshot')->index();
            $table->timestamp('last_check_attempt_at')->nullable()->after('checked_at');
            $table->timestamp('last_validated_at')->nullable()->after('last_check_attempt_at');
            $table->timestamp('last_failed_at')->nullable()->after('last_validated_at');
            $table->text('last_error')->nullable()->after('last_failed_at');
        });

        DB::table('organization_licenses')->orderBy('id')->chunkById(200, function ($licenses): void {
            foreach ($licenses as $license) {
                $snapshot = json_decode((string) $license->snapshot, true) ?: [];
                $valid = (bool) ($snapshot['valid'] ?? false);
                DB::table('organization_licenses')->where('id', $license->id)->update([
                    'status' => (string) ($snapshot['status'] ?? data_get($snapshot, 'license.status', $valid ? 'active' : 'pending')),
                    'last_check_attempt_at' => $license->checked_at,
                    'last_validated_at' => $valid ? $license->checked_at : null,
                    'last_error' => $valid ? null : ($snapshot['reason'] ?? null),
                ]);
            }
        });

        Schema::create('erpro_license_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('event_type');
            $table->string('tenant_external_id', 100)->index();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('accepted');
            $table->json('payload');
            $table->timestamp('received_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erpro_license_events');

        Schema::table('organization_licenses', function (Blueprint $table) {
            $table->dropIndex(['deployment_type']);
            $table->dropIndex(['status']);
            $table->dropColumn([
                'deployment_type',
                'erpro_license_id',
                'status',
                'last_check_attempt_at',
                'last_validated_at',
                'last_failed_at',
                'last_error',
            ]);
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropUnique(['licensing_external_id']);
            $table->dropIndex(['licensing_status']);
            $table->dropColumn(['licensing_external_id', 'licensing_status']);
        });
    }
};
