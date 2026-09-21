<?php

namespace App\Services\Onboarding;

use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Services\Mail\InstanceMailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use RuntimeException;

final class OnboardingSetupService
{
    public function __construct(
        private readonly InstanceMailService $mailService,
        private readonly OnboardingManager $onboarding,
    ) {}

    /** @param array<string, mixed> $data */
    public function updateOrganization(Organization $organization, User $actor, array $data): void
    {
        $this->assertManager($organization, $actor);
        $organization->fill(collect($data)->only(['name', 'legal_name', 'document', 'email', 'phone', 'timezone'])->all())->save();
        $this->onboarding->recordAction($organization, $actor, 'onboarding.organization_saved', 'organization');
    }

    /** @param array<string, mixed> $data */
    public function saveDepartment(Organization $organization, User $actor, array $data, ?Department $department = null): Department
    {
        $this->assertManager($organization, $actor);
        if ($department && $department->organization_id !== $organization->id) throw new RuntimeException('Departamento não pertence a esta organização.');

        $department ??= new Department(['organization_id' => $organization->id]);
        $department->fill([
            'name' => trim((string) $data['name']),
            'slug' => $this->uniqueSlug($organization, (string) ($data['slug'] ?? $data['name']), $department->id),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'is_active' => (bool) ($data['is_active'] ?? false),
            'is_public_entry' => (bool) ($data['is_public_entry'] ?? false),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ])->save();
        $this->onboarding->recordAction($organization, $actor, 'onboarding.department_saved', 'departments', ['department_id' => $department->id]);

        return $department;
    }

    public function deleteDepartment(Organization $organization, User $actor, Department $department): void
    {
        $this->assertManager($organization, $actor);
        if ($department->organization_id !== $organization->id) throw new RuntimeException('Departamento não pertence a esta organização.');
        if ($department->is_default || $department->conversations()->exists()) throw new RuntimeException('O departamento padrão ou com conversas não pode ser removido.');
        $departmentId = $department->id;
        $department->delete();
        $this->onboarding->recordAction($organization, $actor, 'onboarding.department_deleted', 'departments', ['department_id' => $departmentId]);
    }

    /** @param array<string, mixed> $data */
    public function inviteMember(Organization $organization, User $actor, array $data): User
    {
        $this->assertManager($organization, $actor);
        $email = strtolower(trim((string) $data['email']));
        $existing = User::query()->where('email', $email)->first();
        if ($existing && $existing->organization_id !== $organization->id) throw new RuntimeException('Este e-mail já pertence a outra organização.');

        $departmentIds = $organization->departments()->whereIn('id', (array) ($data['department_ids'] ?? []))->pluck('id')->all();
        $user = DB::transaction(function () use ($organization, $data, $email, $existing, $departmentIds) {
            $user = $existing ?: new User(['organization_id' => $organization->id, 'password' => Hash::make(Str::random(64))]);
            $user->fill(['name' => trim((string) $data['name']), 'email' => $email, 'role' => $data['role'], 'is_active' => true]);
            $user->forceFill(['is_platform_admin' => false])->save();
            $pivot = [];
            foreach ($departmentIds as $departmentId) {
                $pivot[$departmentId] = ['organization_id' => $organization->id, 'role' => $data['role'], 'is_active' => true];
            }
            $user->departments()->sync($pivot);
            return $user;
        });

        $this->onboarding->recordAction($organization, $actor, 'onboarding.member_invited', 'team', ['user_id' => $user->id]);

        $token = Password::broker()->createToken($user);
        $this->mailService->sendWelcomeForUser($user, route('password.reset.form', ['token' => $token, 'email' => $user->email]));
        return $user;
    }

    /** @param array<string, mixed> $data */
    public function saveOperations(Organization $organization, User $actor, array $data): Department
    {
        $this->assertManager($organization, $actor);
        $department = $organization->departments()->findOrFail((int) $data['department_id']);
        $department->update([
            'initial_message' => filled($data['initial_message'] ?? null) ? trim((string) $data['initial_message']) : null,
            'is_public_entry' => (bool) ($data['is_public_entry'] ?? false),
            'show_attendant_name_on_messages' => (bool) ($data['show_attendant_name_on_messages'] ?? false),
        ]);
        $state = OrganizationOnboarding::query()->firstOrCreate(['organization_id' => $organization->id]);
        $metadata = $state->metadata ?? [];
        $metadata['operations_saved_at'] = now()->toIso8601String();
        $metadata['operations_department_id'] = $department->id;
        $state->forceFill(['metadata' => $metadata, 'last_activity_at' => now()])->save();
        $this->onboarding->recordAction($organization, $actor, 'onboarding.operations_saved', 'operations', ['department_id' => $department->id]);
        return $department;
    }

    private function uniqueSlug(Organization $organization, string $value, ?int $ignoreId): string
    {
        $base = Str::slug($value) ?: 'departamento';
        $slug = $base;
        $suffix = 2;
        while ($organization->departments()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }
        return $slug;
    }

    private function assertManager(Organization $organization, User $actor): void
    {
        if ($actor->organization_id !== $organization->id || ! $actor->canManageCompanySettings()) throw new RuntimeException('Usuário sem permissão para administrar este onboarding.');
    }
}
