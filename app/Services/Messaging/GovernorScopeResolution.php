<?php

namespace App\Services\Messaging;

final readonly class GovernorScopeResolution
{
    /** @param array<string, GovernorMode> $policyModes */
    public function __construct(
        public int $organizationId,
        public int $whatsappInstanceId,
        public GovernorMode $mode,
        public array $policyModes,
        public array $sources,
        public array $versions,
        public string $resolutionStatus = 'resolved',
    ) {}

    public static function off(int $organizationId, int $whatsappInstanceId, string $reason): self
    {
        return new self(
            $organizationId,
            $whatsappInstanceId,
            GovernorMode::Off,
            array_fill_keys(array_column(GovernorPolicyId::cases(), 'value'), GovernorMode::Off),
            ['reason' => $reason],
            [],
            match ($reason) {
                'legacy_global_off' => 'explicit_off',
                'configuration_unavailable' => 'read_failed',
                'invalid_identity', 'scope_not_found' => 'invalid_identity',
                default => $reason,
            },
        );
    }

    public function policyMode(GovernorPolicyId $policy): GovernorMode
    {
        return $this->policyModes[$policy->value] ?? GovernorMode::Off;
    }

    public function hasActivePolicy(): bool
    {
        foreach ($this->policyModes as $mode) {
            if ($mode !== GovernorMode::Off) {
                return true;
            }
        }

        return false;
    }

    public function metadata(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'whatsapp_instance_id' => $this->whatsappInstanceId,
            'mode' => $this->mode->value,
            'policies' => array_map(static fn (GovernorMode $mode): string => $mode->value, $this->policyModes),
            'sources' => $this->sources,
            'versions' => $this->versions,
            'resolution_status' => $this->resolutionStatus,
        ];
    }
}
