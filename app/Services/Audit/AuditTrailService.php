<?php

namespace App\Services\Audit;

use App\Models\AuditTrail;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

final readonly class AuditTrailService
{
    public function __construct(private TenantContext $tenantContext) {}

    public function record(
        string $action,
        Model $entity,
        array $before = [],
        array $after = [],
        ?User $actor = null,
        string $source = 'application',
        ?string $correlationId = null,
    ): AuditTrail {
        $organizationId = (int) $entity->getAttribute('organization_id');
        $this->tenantContext->assertOrganization($organizationId);

        return AuditTrail::query()->create([
            'organization_id' => $organizationId,
            'actor_id' => $actor?->id,
            'action' => $action,
            'entity_type' => $entity->getMorphClass(),
            'entity_id' => $entity->getKey(),
            'before' => $before ?: null,
            'after' => $after ?: null,
            'source' => $source,
            'correlation_id' => $correlationId ?? request()?->attributes->get('correlation_id'),
            'occurred_at' => now(),
        ]);
    }
}
