<?php

namespace App\Services\Onboarding;

use App\Models\Organization;
use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Services\Features\EntitlementService;
use App\Services\Mobile\MobileAccessPolicy;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingIntegrationException;

final readonly class ProductReadiness
{
    public function __construct(
        private EntitlementService $entitlements,
        private MobileAccessPolicy $mobile,
        private ErproSchedulingClient $erpro,
        private AutomationEndpointPolicy $automationPolicy,
    ) {}

    public function forUser(User $user, OrganizationOnboarding $state): array
    {
        $organization = $user->organization;
        $canManage = $user->canManageCompanySettings();
        $baseReady = $state->status === 'completed';
        $commercial = $organization->is_active && $organization->isCommerciallyAuthorized();
        $mobile = $this->mobile->allows($user);
        $schedule = $commercial && $this->entitlements->allows($organization, 'scheduling.enabled');
        $automation = $commercial && $this->entitlements->allows($organization, 'automation');
        $scheduleState = $schedule ? $this->scheduleState($organization) : 'unavailable';
        $automationState = $automation ? $this->automationState($organization) : 'unavailable';
        $capabilities = [
            'mobile' => [
                'label' => 'Aplicativo',
                'status' => $mobile ? ($baseReady ? 'ready' : 'setup_required') : 'unavailable',
                'status_label' => $mobile ? ($baseReady ? 'Acesso autorizado' : 'Configuração inicial pendente') : 'Acesso indisponível',
                'detail' => 'Utilize as funções autorizadas após configurar a empresa no portal.',
            ],
            'scheduling' => [
                'label' => 'Agenda integrada',
                'status' => $scheduleState,
                'status_label' => match ($scheduleState) {
                    'ready' => 'Configuração mínima verificada',
                    'setup_required' => 'Configuração pendente',
                    'verification_required' => 'Verificação necessária',
                    default => 'Não disponível',
                },
                'detail' => match ($scheduleState) {
                    'ready' => 'O ERPRO confirmou serviço, profissional vinculado e horário ativo. A disponibilidade é consultada no agendamento.',
                    'setup_required' => 'Cadastre serviço, preço, duração, profissional, vínculo e jornada no ERPRO; depois atualize a página.',
                    'verification_required' => 'Não foi possível verificar a configuração real da agenda no ERPRO.',
                    default => 'Não é necessária para atendimento sem agenda.',
                },
            ],
            'automation' => [
                'label' => 'Automação',
                'status' => $automationState,
                'status_label' => match ($automationState) {
                    'receiver_configured' => 'Receptor externo configurado',
                    'setup_required' => 'Ativação pendente',
                    default => 'Não disponível',
                },
                'detail' => match ($automationState) {
                    'receiver_configured' => 'Motor externo selecionado e receptor publicado com teste bem-sucedido registrado. Não substitui a homologação funcional do workflow.',
                    'setup_required' => 'A equipe autorizada deve configurar, testar e publicar o fluxo. A licença não ativa respostas automáticas.',
                    default => 'O atendimento manual continua conforme os recursos contratados.',
                },
            ],
        ];
        $domain = $organization->domains()->where('is_primary', true)->where('status', 'active')->first();
        $base = $domain ? 'https://'.$domain->domain : rtrim((string) config('app.url'), '/');
        $parts = parse_url($base);
        $valid = is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && filter_var($parts['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true);

        return [
            'schema_version' => 1,
            'base_setup_completed' => $baseReady,
            'can_manage' => $canManage,
            'portal_url' => $canManage && $valid ? rtrim($base, '/').'/onboarding' : null,
            'capabilities' => $capabilities,
        ];
    }

    private function scheduleState(Organization $organization): string
    {
        try {
            $response = $this->erpro->getForAutomation($organization, 'readiness');
        } catch (SchedulingIntegrationException) {
            return 'verification_required';
        }

        $checks = $response['checks'] ?? null;
        $required = ['active_priced_service', 'active_professional', 'linked_professional', 'linked_professional_with_hours'];
        if (($response['schema_version'] ?? null) !== 1 || ! is_bool($response['ready'] ?? null) || ! is_array($checks)) {
            return 'verification_required';
        }
        foreach ($required as $key) {
            if (! is_bool($checks[$key] ?? null)) {
                return 'verification_required';
            }
        }
        $allReady = collect($required)->every(fn ($key) => $checks[$key] === true);
        if ($allReady !== $response['ready']) {
            return 'verification_required';
        }

        return $allReady ? 'ready' : 'setup_required';
    }

    private function automationState(Organization $organization): string
    {
        if (data_get($organization->settings, 'automation_engine', 'internal') !== 'external') {
            return 'setup_required';
        }

        $configured = $organization->automationWebhooks()
            ->where('is_active', true)
            ->where('environment', 'production')
            ->where('release_status', 'production')
            ->where('last_test_status', 'success')
            ->whereNotNull('last_tested_at')
            ->whereIn('event_name', ['message.received', '*'])
            ->get()->contains(fn ($hook) => $this->automationPolicy->accepts($hook->webhook_url));

        return $configured ? 'receiver_configured' : 'setup_required';
    }

}
