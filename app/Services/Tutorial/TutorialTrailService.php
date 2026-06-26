<?php

namespace App\Services\Tutorial;

use App\Models\User;
use App\Models\UserTutorialProgress;

class TutorialTrailService
{
    public function __construct(
        private readonly TutorialCatalogService $catalogService,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function trailsForUser(User $user): array
    {
        $progressMap = $user->tutorialProgress()
            ->get()
            ->keyBy('tutorial_key');

        $trails = array_values(array_filter(
            $this->definitions(),
            fn (array $trail) => $this->userMatchesAudience($user, (string) ($trail['audience'] ?? 'all'))
        ));

        return array_map(function (array $trail) use ($progressMap) {
            $tutorials = [];
            $completedCount = 0;

            foreach ($trail['tutorial_keys'] as $tutorialKey) {
                $tutorial = $this->catalogService->find($tutorialKey);

                if (! $tutorial) {
                    continue;
                }

                /** @var UserTutorialProgress|null $progress */
                $progress = $progressMap->get($tutorialKey);
                $status = $progress?->status ?? UserTutorialProgress::STATUS_NOT_STARTED;
                $isCompleted = $status === UserTutorialProgress::STATUS_COMPLETED;

                if ($isCompleted) {
                    $completedCount++;
                }

                $tutorials[] = [
                    'key' => $tutorial['key'],
                    'title' => $tutorial['title'],
                    'description' => $tutorial['description'] ?? null,
                    'status' => $status,
                    'route_name' => $tutorial['route_names'][0] ?? null,
                    'entry_url' => $this->routeUrlForTutorial($tutorial),
                    'steps_count' => count($tutorial['steps'] ?? []),
                ];
            }

            $totalCount = count($tutorials);
            $nextTutorial = collect($tutorials)->first(fn (array $tutorial) => $tutorial['status'] !== UserTutorialProgress::STATUS_COMPLETED);

            return [
                'key' => $trail['key'],
                'title' => $trail['title'],
                'description' => $trail['description'],
                'audience_label' => $trail['audience_label'],
                'completed_count' => $completedCount,
                'total_count' => $totalCount,
                'progress_percent' => $totalCount > 0 ? (int) floor(($completedCount / $totalCount) * 100) : 0,
                'next_tutorial_key' => $nextTutorial['key'] ?? null,
                'next_tutorial_url' => $nextTutorial['entry_url'] ?? null,
                'tutorials' => $tutorials,
            ];
        }, $trails);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            [
                'key' => 'admin-onboarding',
                'title' => 'Trilha do Administrador',
                'description' => 'Percorre a configuracao geral da plataforma, canais, departamentos, relatorios e suporte operacional.',
                'audience' => 'admins',
                'audience_label' => 'Administrador',
                'tutorial_keys' => [
                    'platform-overview',
                    'whatsapp-instance-overview',
                    'whatsapp-instance-setup',
                    'department-overview',
                    'department-setup',
                    'reports-overview',
                    'notifications-overview',
                    'help-center-overview',
                    'profile-overview',
                ],
            ],
            [
                'key' => 'operator-onboarding',
                'title' => 'Trilha do Atendente',
                'description' => 'Foca na fila, conversa, notificacoes e rotina operacional do atendimento.',
                'audience' => 'conversation_operators',
                'audience_label' => 'Atendente',
                'tutorial_keys' => [
                    'platform-overview',
                    'conversation-operation',
                    'notifications-overview',
                    'help-center-overview',
                    'profile-overview',
                ],
            ],
            [
                'key' => 'department-manager-onboarding',
                'title' => 'Trilha do Gestor de Departamento',
                'description' => 'Mostra como estruturar setores, habilitar cobranca, configurar SLA e acompanhar resultados.',
                'audience' => 'department_managers',
                'audience_label' => 'Gestor de Departamento',
                'tutorial_keys' => [
                    'platform-overview',
                    'department-overview',
                    'department-setup',
                    'reports-overview',
                    'notifications-overview',
                    'help-center-overview',
                ],
            ],
            [
                'key' => 'instance-manager-onboarding',
                'title' => 'Trilha do Gestor de Instancias',
                'description' => 'Percorre a administracao do canal WhatsApp, testes, automacoes e configuracoes da integracao.',
                'audience' => 'instance_managers',
                'audience_label' => 'Gestor de Instancias',
                'tutorial_keys' => [
                    'platform-overview',
                    'whatsapp-instance-overview',
                    'whatsapp-instance-setup',
                    'notifications-overview',
                    'help-center-overview',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $tutorial
     */
    private function routeUrlForTutorial(array $tutorial): ?string
    {
        $routeName = $tutorial['route_names'][0] ?? null;

        return match ($routeName) {
            'conversations.show' => route('conversations.index'),
            default => $routeName ? route($routeName) : null,
        };
    }

    private function userMatchesAudience(User $user, string $audience): bool
    {
        return match ($audience) {
            'all' => true,
            'admins' => $user->isAdmin(),
            'instance_managers' => $user->canManageWhatsappInstances(),
            'department_managers' => $user->canManageDepartmentVariables(),
            'conversation_operators' => ! $user->isViewer(),
            default => false,
        };
    }
}
