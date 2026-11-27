<?php

namespace Tests\Unit;

use App\Models\OrganizationLicense;
use App\Services\Billing\CommercialEntitlementService;
use Tests\TestCase;

class CommercialEntitlementServiceTest extends TestCase
{
    public function test_v2_contract_has_priority_and_uses_effective_without_recalculating_addons(): void
    {
        $license = $this->license([
            'schema_version' => 2,
            'entitlements' => ['whatsapp-meta' => true],
            'limits' => ['max_users' => 99, 'whatsapp_meta' => 7],
            'commercial_contract' => [
                'entitlements' => ['whatsapp_meta' => false],
                'limits' => [
                    'agents' => ['unit' => 'users', 'base' => 10, 'addon' => 5, 'effective' => 15, 'unlimited' => false],
                    'channels' => ['unit' => 'channels', 'base' => 2, 'addon' => 1, 'effective' => 3, 'unlimited' => false],
                    'automations' => ['unit' => 'executions', 'base' => 80, 'addon' => 20, 'effective' => 100, 'unlimited' => false],
                    'ai_daily_requests' => ['unit' => 'requests_per_day', 'base' => 20, 'addon' => 5, 'effective' => 25, 'unlimited' => false],
                ],
            ],
        ]);
        $service = app(CommercialEntitlementService::class);

        $this->assertSame([
            'key' => 'agents', 'unit' => 'users', 'effective' => 15,
            'unlimited' => false, 'source' => 'commercial_contract_v2',
        ], $service->limit($license, 'agents'));
        $this->assertSame(3, $service->limit($license, 'channels')['effective']);
        $this->assertSame(100, $service->limit($license, 'automations')['effective']);
        $this->assertSame(25, $service->limit($license, 'ai_daily_requests')['effective']);
        $this->assertFalse($service->entitlement($license, 'whatsapp_meta'));
        $this->assertFalse($service->entitlement($license, 'whatsapp-meta'));
    }

    public function test_v1_and_partial_v2_use_explicit_legacy_fallbacks_including_zero(): void
    {
        $v1 = $this->license([
            'entitlements' => ['conversations' => true, 'audio-transcription' => true],
            'limits' => ['max_users' => 0, 'storage_bytes' => '21474836480'],
        ]);
        $partialV2 = $this->license([
            'schema_version' => 2,
            'limits' => ['max_departments' => 6],
            'commercial_contract' => ['entitlements' => [], 'limits' => []],
        ]);
        $service = app(CommercialEntitlementService::class);

        $this->assertSame(0, $service->limit($v1, 'agents')['effective']);
        $this->assertSame('legacy_contract_v1', $service->limit($v1, 'agents')['source']);
        $this->assertSame(20 * 1_073_741_824, $service->limit($v1, 'storage')['effective']);
        $this->assertTrue($service->entitlement($v1, 'attendance'));
        $this->assertTrue($service->entitlement($v1, 'audio_transcription'));
        $this->assertSame(6, $service->limit($partialV2, 'departments')['effective']);
        $this->assertNull($service->limit($partialV2, 'channels'));
    }

    public function test_unlimited_keeps_null_effective_and_never_uses_magic_values(): void
    {
        $license = $this->license([
            'schema_version' => 2,
            'commercial_contract' => ['limits' => [
                'storage' => ['unit' => 'bytes', 'base' => null, 'addon' => 0, 'effective' => null, 'unlimited' => true],
            ]],
        ]);

        $this->assertSame([
            'key' => 'storage', 'unit' => 'bytes', 'effective' => null,
            'unlimited' => true, 'source' => 'commercial_contract_v2',
        ], app(CommercialEntitlementService::class)->limit($license, 'storage'));
    }

    private function license(array $snapshot): OrganizationLicense
    {
        return new OrganizationLicense(['snapshot' => $snapshot]);
    }
}
