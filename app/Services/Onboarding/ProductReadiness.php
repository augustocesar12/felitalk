<?php

namespace App\Services\Onboarding;

use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Services\Features\EntitlementService;
use App\Services\Mobile\MobileAccessPolicy;

final readonly class ProductReadiness
{
    public function __construct(private EntitlementService $entitlements, private MobileAccessPolicy $mobile) {}

    public function forUser(User $user, OrganizationOnboarding $state): array
    {
        $organization = $user->organization;
        $canManage = $user->canManageCompanySettings();
        $baseReady = $state->status === 'completed';
        $commercial = $organization->is_active && $organization->isCommerciallyAuthorized();
        $mobile = $this->mobile->allows($user);
        $schedule = $commercial && $this->entitlements->allows($organization, 'scheduling.enabled');
        $automation = $commercial && $this->entitlements->allows($organization, 'automation');
        $capabilities = [
            'mobile' => [
                'label' => 'Aplicativo',
                'status' => $mobile ? ($baseReady ? 'ready' : 'setup_required') : 'unavailable',
                'status_label' => $mobile ? ($baseReady ? 'Acesso autorizado' : 'Configuração inicial pendente') : 'Acesso indisponível',
                'detail' => 'Utilize as funções autorizadas após configurar a empresa no portal.',
            ],
            'scheduling' => [
                'label' => 'Agenda integrada',
                'status' => $schedule ? 'verification_required' : 'unavailable',
                'status_label' => $schedule ? 'Verificação necessária' : 'Não disponível',
                'detail' => $schedule ? 'Valide serviços, profissionais, preços, horários e integração ERPRO.' : 'Não é necessária para atendimento sem agenda.',
            ],
            'automation' => [
                'label' => 'Automação',
                'status' => $automation ? 'verification_required' : 'unavailable',
                'status_label' => $automation ? 'Verificação necessária' : 'Não disponível',
                'detail' => $automation ? 'A equipe autorizada deve configurar, testar e publicar o fluxo. A licença não ativa respostas automáticas.' : 'O atendimento manual continua conforme os recursos contratados.',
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
}
