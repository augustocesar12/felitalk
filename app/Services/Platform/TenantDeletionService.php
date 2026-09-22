<?php

namespace App\Services\Platform;

use App\Models\Organization;
use App\Models\PlatformAccessSession;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TenantDeletionService
{
    public function delete(Organization $organization, User $actor, string $ipAddress): void
    {
        if (! config('platform.tenant_deletion_enabled')) {
            throw new RuntimeException('A exclusão de tenants está desabilitada neste ambiente.');
        }
        if (! $actor->isSuperAdmin()) {
            throw new RuntimeException('Somente um super administrador pode excluir tenants.');
        }
        if ($actor->organization_id === $organization->id) {
            throw new RuntimeException('Não é possível excluir a organização vinculada à conta atual.');
        }
        if ($organization->users()->where('is_platform_admin', true)->exists()) {
            throw new RuntimeException('Remova o vínculo de administradores da plataforma antes de excluir este tenant.');
        }

        DB::transaction(function () use ($organization, $actor, $ipAddress) {
            $tenant = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $metadata = [
                'deleted_organization_id' => $tenant->id,
                'deleted_organization_name' => $tenant->name,
                'erpro_customer_external_id' => $tenant->erpro_customer_external_id,
                'erpro_license_id' => $tenant->erpro_license_id,
                'users' => $tenant->users()->count(),
                'conversations' => $tenant->conversations()->withTrashed()->count(),
                'whatsapp_instances' => $tenant->whatsappInstances()->count(),
            ];

            PlatformAccessSession::query()->where('organization_id', $tenant->id)->delete();
            $tenant->users()->where('is_platform_admin', false)->get()->each->delete();
            $tenant->delete();

            PlatformAuditLog::query()->create([
                'actor_id' => $actor->id,
                'organization_id' => $metadata['deleted_organization_id'],
                'action' => 'organization.hard_deleted',
                'route' => request()?->route()?->getName(),
                'ip_address' => $ipAddress,
                'metadata' => $metadata,
            ]);
        });
    }
}
