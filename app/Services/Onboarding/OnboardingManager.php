<?php

namespace App\Services\Onboarding;

use App\Models\OnboardingEvent;
use App\Models\Organization;
use App\Models\OrganizationOnboarding;
use App\Models\PlatformAuditLog;
use App\Models\PlatformRegistration;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class OnboardingManager
{
    public const STEPS = ['organization', 'channel', 'departments', 'team', 'operations', 'review'];

    public function state(Organization $organization): OrganizationOnboarding
    {
        $state = OrganizationOnboarding::query()->firstOrCreate(
            ['organization_id' => $organization->id],
            ['status' => $this->initialStatus($organization), 'current_step' => 'organization', 'last_activity_at' => now()]
        );

        if ($state->status !== 'completed' && ! $organization->usesLegacyLocalLicensing()) {
            $authorized = $this->isProvisioned($organization) && $organization->licensing_status === 'licensed';
            $nextStatus = $authorized ? ($state->started_at ? 'in_progress' : 'not_started') : 'blocked';
            if ($state->status !== $nextStatus) {
                $state->forceFill([
                    'status' => $nextStatus,
                    'last_error' => $authorized ? null : 'Aguardando ativação ou regularização da licença no ERPRO.',
                    'last_activity_at' => now(),
                ])->save();
            }
        }

        return $state;
    }

    public function start(Organization $organization, User $actor): OrganizationOnboarding
    {
        $this->assertManager($actor, $organization);

        return DB::transaction(function () use ($organization, $actor) {
            $state = OrganizationOnboarding::query()->where('organization_id', $organization->id)->lockForUpdate()->first()
                ?? OrganizationOnboarding::query()->create(['organization_id' => $organization->id, 'status' => 'not_started', 'current_step' => 'organization']);

            if ($state->status === 'completed') {
                return $state;
            }

            $authorized = $this->isProvisioned($organization) && $organization->licensing_status === 'licensed';
            $state->forceFill([
                'status' => $authorized ? 'in_progress' : 'blocked',
                'started_at' => $state->started_at ?? now(),
                'last_activity_at' => now(),
                'last_error' => $authorized ? null : 'Aguardando ativação ou regularização da licença no ERPRO.',
            ])->save();
            $this->event($organization, $actor, 'onboarding.started', 'organization', ['license_status' => $organization->licensing_status]);

            return $state;
        });
    }

    public function completeStep(Organization $organization, User $actor, string $step): OrganizationOnboarding
    {
        $this->assertManager($actor, $organization);
        if (! in_array($step, self::STEPS, true) || $step === 'review') {
            throw new RuntimeException('Etapa de onboarding inválida.');
        }
        $this->assertLicensed($organization);

        return DB::transaction(function () use ($organization, $actor, $step) {
            $state = $this->state($organization);
            $state = OrganizationOnboarding::query()->lockForUpdate()->findOrFail($state->id);
            $expected = array_search($state->current_step, self::STEPS, true);
            $requested = array_search($step, self::STEPS, true);
            if ($requested > $expected) {
                throw new RuntimeException('Conclua as etapas anteriores antes de continuar.');
            }
            $this->assertStepReady($organization, $step);
            $completed = array_values(array_unique([...($state->metadata['completed_steps'] ?? []), $step]));
            $next = self::STEPS[min($requested + 1, count(self::STEPS) - 1)];
            $state->forceFill(['status' => 'in_progress', 'current_step' => $next, 'started_at' => $state->started_at ?? now(),
                'last_activity_at' => now(), 'last_error' => null, 'metadata' => array_merge($state->metadata ?? [], ['completed_steps' => $completed])])->save();
            $this->event($organization, $actor, 'onboarding.step_completed', $step);

            return $state;
        });
    }

    public function revisit(Organization $organization, User $actor, string $step): OrganizationOnboarding
    {
        $this->assertManager($actor, $organization);
        $state = $this->state($organization);
        $completed = $state->metadata['completed_steps'] ?? [];
        if (! in_array($step, self::STEPS, true) || ($step !== $state->current_step && ! in_array($step, $completed, true))) {
            throw new RuntimeException('Esta etapa ainda não está disponível.');
        }
        $state->forceFill(['current_step' => $step, 'last_activity_at' => now()])->save();

        return $state;
    }

    public function channelEvent(Organization $organization, ?User $actor, string $type, string $provider, array $metadata = []): void
    {
        $state = $this->state($organization);
        $safe = array_intersect_key($metadata, array_flip(['instance_id', 'status', 'error_code']));
        $state->forceFill(['last_activity_at' => now(), 'last_error' => $type === 'onboarding.channel_failed' ? ($safe['error_code'] ?? 'channel_error') : null])->save();
        $this->event($organization, $actor, $type, 'channel', ['provider' => $provider] + $safe);
    }

    public function recordAction(Organization $organization, User $actor, string $type, string $step, array $metadata = []): void
    {
        $this->assertManager($actor, $organization);
        $this->event($organization, $actor, $type, $step, $metadata);
    }

    public function beginMetaAuthorization(Organization $organization, User $actor, string $nonce): void
    {
        $this->assertManager($actor, $organization);
        $this->assertProviderAllowed($organization, 'whatsapp_meta');
        $state = $this->state($organization);
        $metadata = $state->metadata ?? [];
        $metadata['meta_authorization'] = ['nonce_hash' => hash('sha256', $nonce), 'expires_at' => now()->addMinutes(15)->timestamp, 'consumed_at' => null];
        $state->forceFill(['status' => 'in_progress', 'current_step' => 'channel', 'last_activity_at' => now(), 'metadata' => $metadata])->save();
        $this->channelEvent($organization, $actor, 'onboarding.channel_started', 'whatsapp_meta');
    }

    public function consumeMetaAuthorization(Organization $organization, string $nonce): bool
    {
        return DB::transaction(function () use ($organization, $nonce) {
            $state = OrganizationOnboarding::query()->where('organization_id', $organization->id)->lockForUpdate()->first();
            $auth = $state?->metadata['meta_authorization'] ?? null;
            if (! is_array($auth) || ($auth['expires_at'] ?? 0) < now()->timestamp || ! hash_equals((string) ($auth['nonce_hash'] ?? ''), hash('sha256', $nonce))) {
                return false;
            }
            if (! empty($auth['consumed_at'])) {
                return false;
            }
            $metadata = $state->metadata ?? [];
            $metadata['meta_authorization']['consumed_at'] = now()->toIso8601String();
            $state->forceFill(['metadata' => $metadata, 'last_activity_at' => now()])->save();

            return true;
        });
    }

    public function completedMetaAuthorization(Organization $organization, string $nonce, string $fingerprint): ?WhatsappInstance
    {
        $auth = $organization->onboarding()->first()?->metadata['meta_authorization'] ?? null;
        if (! is_array($auth) || ($auth['expires_at'] ?? 0) < now()->timestamp
            || ! hash_equals((string) ($auth['nonce_hash'] ?? ''), hash('sha256', $nonce))
            || ! hash_equals((string) ($auth['completion']['fingerprint'] ?? ''), $fingerprint)
            || empty($auth['consumed_at'])) {
            return null;
        }

        return WhatsappInstance::query()->where('organization_id', $organization->id)
            ->where('provider', 'whatsapp_cloud_api')->where('is_active', true)->where('status', 'connected')
            ->find($auth['completion']['instance_id'] ?? 0);
    }

    public function completeMetaAuthorization(Organization $organization, string $nonce, string $fingerprint, WhatsappInstance $instance): void
    {
        abort_unless($instance->organization_id === $organization->id, 403);
        DB::transaction(function () use ($organization, $nonce, $fingerprint, $instance) {
            $state = OrganizationOnboarding::query()->where('organization_id', $organization->id)->lockForUpdate()->first();
            $auth = $state?->metadata['meta_authorization'] ?? null;
            if (! is_array($auth) || empty($auth['consumed_at'])
                || ! hash_equals((string) ($auth['nonce_hash'] ?? ''), hash('sha256', $nonce))) {
                return;
            }
            $metadata = $state->metadata;
            $metadata['meta_authorization']['completion'] = ['fingerprint' => $fingerprint, 'instance_id' => $instance->id];
            $state->forceFill(['metadata' => $metadata])->save();
        });
    }

    public function diagnostics(Organization $organization): array
    {
        $connected = WhatsappInstance::query()->where('organization_id', $organization->id)->where('is_active', true)->where('status', 'connected')->first();
        $license = $organization->license()->first();
        $licenseValid = $organization->usesLegacyLocalLicensing()
            ? $organization->licensing_status === 'licensed'
            : $organization->licensing_status === 'licensed'
                && $license !== null
                && data_get($license->snapshot, 'valid') === true
                && ($license->valid_until === null || $license->valid_until->isFuture());
        $state = $organization->onboarding()->first();

        return [
            'application_registration' => $this->applicationRegistered($organization),
            'provisioning' => $this->isProvisioned($organization),
            'license' => $licenseValid,
            'tenant' => $organization->is_active && filled($organization->licensing_external_id),
            'organization' => filled($organization->name)
                && filled($organization->document)
                && filter_var($organization->email, FILTER_VALIDATE_EMAIL)
                && in_array($organization->timezone, timezone_identifiers_list(), true),
            'channel' => (bool) $connected,
            'webhook' => $connected ? ($connected->isCloudApiProvider() ? filled($connected->cloudApiWebhookUrl()) : filled(($connected->settings ?? [])['onboarding_webhook_secret'] ?? null)) : false,
            'departments' => $organization->departments()->where('is_active', true)->exists(),
            'administrator' => $organization->users()->where('role', User::ROLE_ADMIN)->where('is_active', true)->exists(),
            'permissions' => $organization->users()->where('role', User::ROLE_ADMIN)->where('is_active', true)->exists(),
            'operations' => filled(data_get($state?->metadata, 'operations_saved_at')),
            'felimeet' => $organization->hasFeature('felimeet'),
        ];
    }

    public function complete(Organization $organization, User $actor): OrganizationOnboarding
    {
        $this->assertManager($actor, $organization);
        $this->assertLicensed($organization);
        $diagnostics = $this->diagnostics($organization);
        if (collect($diagnostics)->except('felimeet')->contains(false)) {
            throw new RuntimeException('O diagnóstico ainda possui itens pendentes. Revise a configuração antes de concluir.');
        }
        $state = $this->state($organization);
        if ($state->status !== 'completed') {
            $state->forceFill(['status' => 'completed', 'current_step' => 'review', 'completed_at' => now(), 'last_activity_at' => now(), 'last_error' => null])->save();
            $this->event($organization, $actor, 'onboarding.completed', 'review', ['diagnostics' => $diagnostics]);
        }

        return $state;
    }

    public function providerAllowed(Organization $organization, string $provider): bool
    {
        return $organization->usesLegacyLocalLicensing() || $organization->hasFeature($provider);
    }

    public function assertProviderAllowed(Organization $organization, string $provider): void
    {
        if (! $organization->usesLegacyLocalLicensing()) {
            $this->assertLicensed($organization);
        }
        if (! $organization->hasFeature('attendance')) {
            throw new RuntimeException('O atendimento não está incluído nos recursos liberados para esta organização.');
        }
        if (! $this->providerAllowed($organization, $provider)) {
            throw new RuntimeException('Este provider não está incluído nos recursos liberados pelo ERPRO.');
        }
    }

    private function assertStepReady(Organization $organization, string $step): void
    {
        if ($step === 'organization' && ! $this->diagnostics($organization)['organization']) {
            throw new RuntimeException('Preencha nome, documento, e-mail e timezone válidos.');
        }
        if ($step === 'channel' && ! $this->diagnostics($organization)['channel']) {
            throw new RuntimeException('Conecte um canal antes de continuar.');
        }
        if ($step === 'departments' && ! $this->diagnostics($organization)['departments']) {
            throw new RuntimeException('Configure ao menos um departamento ativo.');
        }
        if ($step === 'team' && ! $this->diagnostics($organization)['administrator']) {
            throw new RuntimeException('A organização precisa de um administrador ativo.');
        }
        if ($step === 'operations' && ! $this->diagnostics($organization)['operations']) {
            throw new RuntimeException('Salve a configuração operacional antes de continuar.');
        }
    }

    private function assertLicensed(Organization $organization): void
    {
        if (! $this->applicationRegistered($organization)) {
            throw new RuntimeException('O FeliTalk ainda não foi registrado no Control Plane do ERPRO.');
        }
        if (! $this->isProvisioned($organization)) {
            throw new RuntimeException('O ambiente da organização ainda está sendo provisionado pelo ERPRO.');
        }
        if (! $this->diagnostics($organization)['license']) {
            throw new RuntimeException('A licença precisa estar ativa e validada pelo ERPRO para continuar.');
        }
    }

    public function applicationRegistered(Organization $organization): bool
    {
        return ($organization->provisioning_status ?: 'legacy_provisioned') === 'legacy_provisioned'
            || PlatformRegistration::query()->where('app_slug', 'felitalk')->where('registration_status', 'registered')->exists();
    }

    public function isProvisioned(Organization $organization): bool
    {
        return in_array($organization->provisioning_status ?: 'legacy_provisioned', ['provisioned', 'legacy_provisioned'], true);
    }

    private function assertManager(User $actor, Organization $organization): void
    {
        if ($actor->organization_id !== $organization->id || ! $actor->canManageCompanySettings()) {
            throw new RuntimeException('Usuário sem permissão para administrar este onboarding.');
        }
    }

    private function event(Organization $organization, ?User $actor, string $type, ?string $step, array $metadata = []): void
    {
        $eventId = (string) Str::uuid();
        OnboardingEvent::query()->create(['event_id' => $eventId, 'organization_id' => $organization->id,
            'actor_id' => $actor?->id, 'type' => $type, 'step' => $step, 'metadata' => $metadata ?: null, 'occurred_at' => now()]);
        PlatformAuditLog::query()->create([
            'actor_id' => $actor?->id,
            'organization_id' => $organization->id,
            'action' => $type,
            'route' => request()?->route()?->getName(),
            'ip_address' => request()?->ip(),
            'metadata' => ['event_id' => $eventId, 'step' => $step] + $metadata,
        ]);
    }

    private function initialStatus(Organization $organization): string
    {
        if ($organization->usesLegacyLocalLicensing()) {
            return 'completed';
        }

        return $this->isProvisioned($organization) && $organization->licensing_status === 'licensed' ? 'not_started' : 'blocked';
    }
}
