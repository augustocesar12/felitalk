<?php

namespace App\Services\Customers;

use App\Models\AuditTrail;
use App\Models\CustomerCompany;
use App\Models\User;

class CustomerCompanyAudit
{
    public function record(
        CustomerCompany $company,
        string $action,
        ?User $actor = null,
        ?array $before = null,
        ?array $after = null,
        string $source = 'panel',
    ): AuditTrail {
        return AuditTrail::query()->create([
            'organization_id' => $company->organization_id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'entity_type' => CustomerCompany::class,
            'entity_id' => $company->id,
            'before' => $before,
            'after' => $after,
            'source' => $source,
            'occurred_at' => now(),
        ]);
    }
}
