<?php

namespace App\Services\Billing;

use App\Models\OrganizationLicense;

final class CommercialEntitlementService
{
    /** @var array<string, list<string>> */
    private const ENTITLEMENT_ALIASES = [
        'attendance' => ['attendance', 'conversations'],
        'whatsapp_meta' => ['whatsapp_meta', 'whatsapp-meta'],
        'crm' => ['crm', 'opportunities'],
        'automation' => ['automation', 'automations', 'automation_advanced'],
        'ai' => ['ai', 'ai_summary'],
        'felimeet' => ['felimeet', 'meetings'],
        'processes' => ['processes'],
        'audio_transcription' => ['audio_transcription', 'audio-transcription'],
        'scheduling.enabled' => ['scheduling.enabled'],
        'assistant.enabled' => ['assistant.enabled'],
    ];

    /** @var array<string, list<string>> */
    private const LIMIT_ALIASES = [
        'agents' => ['agents', 'max_users', 'users'],
        'departments' => ['departments', 'max_departments'],
        'channels' => ['channels', 'max_channels', 'instances', 'whatsapp_meta', 'whatsapp-meta'],
        'storage' => ['storage', 'storage_bytes'],
        'automations' => ['automations', 'automation_executions', 'automation'],
        'ai_daily_requests' => ['ai_daily_requests', 'ai_requests_daily'],
        'ai_monthly_tokens' => ['ai_monthly_tokens', 'ai_tokens_monthly'],
        'ai_monthly_budget_cents' => ['ai_monthly_budget_cents'],
        'ai_concurrency' => ['ai_concurrency'],
        'ai_timeout_seconds' => ['ai_timeout_seconds'],
        'ai_output_tokens' => ['ai_output_tokens'],
        'transcription_minutes' => ['transcription_minutes', 'audio_transcription_minutes'],
    ];

    /** @var array<string, string> */
    private const LIMIT_UNITS = [
        'agents' => 'users',
        'departments' => 'departments',
        'channels' => 'channels',
        'storage' => 'bytes',
        'automations' => 'executions',
        'ai_daily_requests' => 'requests_per_day',
        'ai_monthly_tokens' => 'tokens_per_month',
        'ai_monthly_budget_cents' => 'usd_cents_per_month',
        'ai_concurrency' => 'concurrent_requests',
        'ai_timeout_seconds' => 'seconds',
        'ai_output_tokens' => 'tokens_per_request',
        'transcription_minutes' => 'minutes_per_month',
    ];

    public function schemaVersion(OrganizationLicense $license): int
    {
        return max(1, (int) data_get($license->snapshot, 'schema_version', 1));
    }

    /** @return array<string, mixed>|null */
    public function plan(OrganizationLicense $license): ?array
    {
        $plan = data_get($license->snapshot, 'plan');

        if (is_string($plan) && $plan !== '') {
            return ['name' => $plan, 'slug' => null, 'status' => null];
        }

        return is_array($plan) ? $plan : null;
    }

    /** @return array<string, bool> */
    public function entitlements(OrganizationLicense $license): array
    {
        $snapshot = (array) ($license->snapshot ?? []);
        $legacy = (array) ($snapshot['entitlements'] ?? []);
        $commercial = $this->schemaVersion($license) >= 2
            ? (array) data_get($snapshot, 'commercial_contract.entitlements', [])
            : [];
        $resolved = [];

        foreach (array_keys(self::ENTITLEMENT_ALIASES) as $canonical) {
            $value = $this->entitlementValue($commercial, $canonical);
            $value ??= $this->entitlementValue($legacy, $canonical);

            if ($value !== null) {
                $resolved[$canonical] = $value;
            }
        }

        foreach ($commercial + $legacy as $key => $value) {
            if (is_string($key) && is_bool($value) && ! array_key_exists($key, $resolved)) {
                $resolved[$key] = $value;
            }
        }

        return $resolved;
    }

    public function entitlement(OrganizationLicense $license, string $capability): ?bool
    {
        $snapshot = (array) ($license->snapshot ?? []);
        if ($this->schemaVersion($license) >= 2) {
            $value = $this->entitlementValue((array) data_get($snapshot, 'commercial_contract.entitlements', []), $capability);
            if ($value !== null) {
                return $value;
            }
        }

        $value = $this->entitlementValue((array) ($snapshot['entitlements'] ?? []), $capability);
        if ($value !== null) {
            return $value;
        }

        foreach ($this->aliasesForEntitlement($capability) as $alias) {
            if (in_array($alias, (array) ($snapshot['modules'] ?? []), true)) {
                return true;
            }
        }

        return null;
    }

    /** @return array{key:string,unit:string,effective:int|null,unlimited:bool,source:string}|null */
    public function limit(OrganizationLicense $license, string $key): ?array
    {
        $snapshot = (array) ($license->snapshot ?? []);
        $v2Limits = (array) data_get($snapshot, 'commercial_contract.limits', []);

        if ($this->schemaVersion($license) >= 2 && array_key_exists($key, $v2Limits) && is_array($v2Limits[$key])) {
            $row = $v2Limits[$key];
            $unlimited = ($row['unlimited'] ?? false) === true;
            $effective = $unlimited ? null : $this->nonNegativeInteger($row['effective'] ?? null);

            return [
                'key' => $key,
                'unit' => is_string($row['unit'] ?? null) && $row['unit'] !== '' ? $row['unit'] : $this->unitFor($key),
                'effective' => $effective,
                'unlimited' => $unlimited,
                'source' => 'commercial_contract_v2',
            ];
        }

        $legacy = (array) ($snapshot['limits'] ?? []);
        foreach ($this->aliasesForLimit($key) as $alias) {
            if (! array_key_exists($alias, $legacy)) {
                continue;
            }

            $effective = $this->nonNegativeInteger($legacy[$alias]);
            if ($effective === null) {
                continue;
            }

            return [
                'key' => $key,
                'unit' => $this->unitFor($key),
                'effective' => $effective,
                'unlimited' => false,
                'source' => 'legacy_contract_v1',
            ];
        }

        return null;
    }

    /** @param array<string, mixed> $values */
    private function entitlementValue(array $values, string $capability): ?bool
    {
        foreach ($this->aliasesForEntitlement($capability) as $alias) {
            if (array_key_exists($alias, $values) && is_bool($values[$alias])) {
                return $values[$alias];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function aliasesForEntitlement(string $capability): array
    {
        if (array_key_exists($capability, self::ENTITLEMENT_ALIASES)) {
            return self::ENTITLEMENT_ALIASES[$capability];
        }

        foreach (self::ENTITLEMENT_ALIASES as $canonical => $aliases) {
            if (in_array($capability, $aliases, true)) {
                return array_values(array_unique([$canonical, ...$aliases]));
            }
        }

        return [$capability];
    }

    /** @return list<string> */
    private function aliasesForLimit(string $key): array
    {
        return self::LIMIT_ALIASES[$key] ?? [$key];
    }

    private function unitFor(string $key): string
    {
        return self::LIMIT_UNITS[$key] ?? 'units';
    }

    private function nonNegativeInteger(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return null;
        }

        return max(0, (int) $value);
    }
}
