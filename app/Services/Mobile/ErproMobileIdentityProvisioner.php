<?php

namespace App\Services\Mobile;

use App\Models\Department;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ErproMobileIdentityProvisioner
{
    public function provision(Organization $organization, array $identity): User
    {
        $erproId = (string) ($identity['id'] ?? '');
        $email = Str::lower(trim((string) ($identity['email'] ?? '')));
        $role = $identity['role'] ?? null;
        $scopedRole = ($identity['role_source'] ?? null) === 'felitalk';
        abort_unless($erproId !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)
            && in_array($role, [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ATTENDANT], true), 403);

        $user = DB::transaction(function () use ($organization, $identity, $erproId, $email, $role, $scopedRole) {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $reference = ExternalReference::query()->where([
                'organization_id' => $organization->id,
                'entity_type' => User::class,
                'system' => 'erpro',
                'resource_type' => 'user',
                'external_id' => $erproId,
            ])->first();
            $user = $reference ? User::query()->findOrFail($reference->entity_id) : null;
            abort_if($user && ((int) $user->organization_id !== (int) $organization->id
                || ! $user->is_active || $user->is_platform_admin
                || (! $scopedRole && $user->role !== $role)), 403,
                'O vínculo deste usuário precisa ser revisado pelo administrador.');

            if (! $user) {
                $internalEmail = 'erpro-'.substr(hash('sha256', $organization->id.':'.$erproId), 0, 32).'@mobile.felitalk.invalid';
                $user = User::create([
                    'organization_id' => $organization->id,
                    'name' => (string) ($identity['name'] ?? $email),
                    'email' => $internalEmail,
                    'password' => Str::random(64),
                    'role' => $role,
                    'is_active' => true,
                ]);
            }

            if ($scopedRole && $user->role !== $role) {
                $user->update(['role' => $role]);
                // Existing sessions must not retain an earlier privilege.
                $user->tokens()->delete();
            }

            // ERPRO is the identity source; keep the local display name current.
            $name = trim((string) ($identity['name'] ?? ''));
            if ($name !== '' && $user->name !== $name) {
                $user->update(['name' => $name]);
            }
            if ($reference && isset($reference->metadata['remote_email'])
                && $reference->metadata['remote_email'] !== $email) {
                $user->tokens()->delete();
            }

            $metadata = array_replace($reference?->metadata ?? [], [
                'remote_email' => $email,
                'remote_name' => (string) ($identity['name'] ?? $email),
            ]);
            if ($reference) {
                $reference->update(['metadata' => $metadata]);
            } else {
                ExternalReference::create([
                    'organization_id' => $organization->id,
                    'entity_type' => User::class,
                    'entity_id' => $user->id,
                    'system' => 'erpro',
                    'resource_type' => 'user',
                    'external_id' => $erproId,
                    'metadata' => $metadata,
                ]);
            }

            return $user;
        }, 3);

        $reference = ExternalReference::query()->where([
            'organization_id' => $organization->id,
            'entity_type' => User::class,
            'entity_id' => $user->id,
            'system' => 'erpro',
            'resource_type' => 'user',
            'external_id' => $erproId,
        ])->first();
        if (($reference?->metadata['conversation_access_scope'] ?? null) === 'all_departments') {
            $this->grantConversationAccess($user, [
                'enabled' => true,
                'scope' => 'all_departments',
            ]);
        }

        return $user;
    }

    public function grantConversationAccess(User $user, array $access): void
    {
        if (! ($access['enabled'] ?? false)) {
            return;
        }

        abort_unless(($access['scope'] ?? null) === 'all_departments', 422,
            'O escopo de conversas informado não é suportado.');
        $departmentIds = Department::query()
            ->where('organization_id', $user->organization_id)
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $memberships = collect($departmentIds)->mapWithKeys(fn (int $departmentId): array => [
            $departmentId => [
                'organization_id' => $user->organization_id,
                'role' => 'attendant',
                'job_title' => 'Profissional',
                'hierarchy_level' => 0,
                'can_view_descendant_histories' => false,
                'is_active' => true,
            ],
        ])->all();
        // Grant new departments without overwriting manually assigned pivot roles.
        $existing = $user->departments()->pluck('departments.id')->map(fn ($id) => (int) $id)->all();
        $user->departments()->syncWithoutDetaching(array_diff_key($memberships, array_flip($existing)));

        ExternalReference::query()->where([
            'organization_id' => $user->organization_id,
            'entity_type' => User::class,
            'entity_id' => $user->id,
            'system' => 'erpro',
            'resource_type' => 'user',
        ])->get()->each(function (ExternalReference $reference) use ($departmentIds): void {
            $reference->update(['metadata' => array_replace($reference->metadata ?? [], [
                'conversation_access_scope' => 'all_departments',
                'conversation_department_ids' => $departmentIds,
            ])]);
        });
    }
}
