<?php

namespace App\Tenancy;

use App\Models\Organization;
use Closure;
use Illuminate\Support\Facades\Log;
use LogicException;

class TenantContext
{
    private ?int $organizationId = null;

    private ?Organization $organization = null;

    public function set(Organization|int $organization): void
    {
        $organizationId = $organization instanceof Organization
            ? (int) $organization->getKey()
            : $organization;

        if ($organizationId < 1) {
            throw new LogicException('A valid organization is required for the tenant context.');
        }

        if ($this->organizationId !== null && $this->organizationId !== $organizationId) {
            throw new LogicException('The tenant context cannot be changed while it is active.');
        }

        $this->organizationId = $organizationId;
        $this->organization = $organization instanceof Organization ? $organization : null;
        Log::shareContext(['tenant_id' => $organizationId]);
    }

    public function hasTenant(): bool
    {
        return $this->organizationId !== null;
    }

    public function id(): int
    {
        if ($this->organizationId === null) {
            throw new LogicException('Tenant context has not been initialized.');
        }

        return $this->organizationId;
    }

    public function organization(): Organization
    {
        if ($this->organization === null) {
            $this->organization = Organization::query()->findOrFail($this->id());
        }

        return $this->organization;
    }

    public function assertOrganization(Organization|int $organization): void
    {
        $organizationId = $organization instanceof Organization
            ? (int) $organization->getKey()
            : $organization;

        if ($this->id() !== $organizationId) {
            throw new LogicException('The resource does not belong to the active tenant.');
        }
    }

    public function run(Organization|int $organization, Closure $callback): mixed
    {
        if ($this->hasTenant()) {
            $this->assertOrganization($organization);

            return $callback($this);
        }

        $this->set($organization);

        try {
            return $callback($this);
        } finally {
            $this->clear();
        }
    }

    public function clear(): void
    {
        $this->organizationId = null;
        $this->organization = null;
        Log::withoutContext(['tenant_id']);
    }
}
