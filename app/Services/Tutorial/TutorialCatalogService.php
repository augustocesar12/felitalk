<?php

namespace App\Services\Tutorial;

use App\Models\User;

class TutorialCatalogService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return [
            [
                'key' => 'platform-overview',
                'title' => 'Visao geral da plataforma',
                'description' => 'Apresenta a navegacao principal, a fila e como o atendimento se organiza.',
                'audience' => 'all',
                'auto_launch' => true,
                'route_names' => ['conversations.index'],
                'steps' => [
                    [
                        'selector' => '#sidebar',
                        'title' => 'Mapa principal da plataforma',
                        'body' => 'O menu lateral organiza Atendimento, Cadastros, Configuracoes, Conta e Ajuda. Agora o cadastro de departamento tambem fica em Cadastros para facilitar o acesso operacional.',
                        'placement' => 'right',
                    ],
                    [
                        'selector' => '#topbar',
                        'title' => 'Acesso rapido e notificacoes',
                        'body' => 'Na barra superior voce acompanha o contexto da tela e pode abrir o sino de notificacoes internas do portal sem sair da operacao.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#conversationStats',
                        'title' => 'Cards operacionais',
                        'body' => 'Esses indicadores ajudam a enxergar volume, fila, gargalos e distribuicao dos atendimentos antes mesmo de abrir uma conversa.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#myConversationsBlock',
                        'title' => 'Minhas conversas',
                        'body' => 'Aqui ficam seus atendimentos em andamento para retomada rapida, sem depender apenas da busca ou da lista principal.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#conversationFiltersBlock',
                        'title' => 'Filtros da fila',
                        'body' => 'Voce pode buscar por nome, telefone, ultima mensagem, status operacional e departamento para priorizar a triagem.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#conversationListBlock',
                        'title' => 'Lista central de atendimentos',
                        'body' => 'Esta lista concentra conversas externas, internas e chamados. E daqui que o operador entra no atendimento e acompanha a fila viva.',
                        'placement' => 'top',
                    ],
                ],
            ],
            [
                'key' => 'conversation-operation',
                'title' => 'Operacao completa do atendimento',
                'description' => 'Mostra o fluxo principal de trabalho dentro da conversa.',
                'audience' => 'conversation_operators',
                'auto_launch' => true,
                'route_names' => ['conversations.show'],
                'steps' => [
                    [
                        'selector' => '.conversation-actions',
                        'title' => 'Acoes de controle do atendimento',
                        'body' => 'Nesta faixa voce assume a conversa, transfere para outro departamento, direciona a outro atendente, encerra ou reabre quando necessario.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#messageThread',
                        'title' => 'Historico operacional',
                        'body' => 'Aqui ficam mensagens, anexos, comprovantes, QR Codes, contatos compartilhados e eventos relevantes do atendimento.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#replyTemplateButton',
                        'title' => 'Templates manuais',
                        'body' => 'Use templates para acelerar respostas recorrentes. Eles podem aproveitar variaveis da organizacao, do contato e do departamento.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#replyAttachButton',
                        'title' => 'Envio de anexos',
                        'body' => 'Voce pode anexar documentos, imagens e outros arquivos diretamente na resposta, mantendo o historico centralizado.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#quickChargeButton',
                        'title' => 'Geracao de cobranca PIX',
                        'body' => 'Quando o departamento permite cobranca, esse atalho ajuda o atendente a iniciar a rotina de PIX sem sair da conversa.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#replyForm',
                        'title' => 'Resposta ao cliente',
                        'body' => 'Esta e a area principal de resposta. Ela aceita texto, variaveis com barra, templates, anexos e fluxos especiais da conversa.',
                        'placement' => 'top',
                    ],
                ],
            ],
            [
                'key' => 'whatsapp-instance-overview',
                'title' => 'Gestao das instancias WhatsApp',
                'description' => 'Explica a visao geral das instancias e os principais pontos de manutencao.',
                'audience' => 'instance_managers',
                'auto_launch' => true,
                'route_names' => ['settings.whatsapp-instances.index'],
                'steps' => [
                    [
                        'selector' => '.page-header',
                        'title' => 'Cadastro de canais oficiais',
                        'body' => 'Nesta tela voce administra os canais integrados com a plataforma. Cada instancia representa um ambiente ativo de WhatsApp.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '.page-header .btn-primary-erpro',
                        'title' => 'Criar nova instancia',
                        'body' => 'Use esse botao para cadastrar uma nova integracao e depois configurar automacoes, notificacoes, templates e webhooks.',
                        'placement' => 'left',
                    ],
                    [
                        'selector' => '#whatsappInstancesTableBlock',
                        'title' => 'Lista operacional das instancias',
                        'body' => 'A grade mostra provider, chave da instancia, telefone, status de conexao e os atalhos principais de editar e testar.',
                        'placement' => 'top',
                    ],
                ],
            ],
            [
                'key' => 'whatsapp-instance-setup',
                'title' => 'Configuracao detalhada da instancia',
                'description' => 'Ensina os campos essenciais e as automacoes da integracao do WhatsApp.',
                'audience' => 'instance_managers',
                'auto_launch' => true,
                'route_names' => ['settings.whatsapp-instances.create', 'settings.whatsapp-instances.edit'],
                'steps' => [
                    [
                        'selector' => 'select[name="provider"]',
                        'title' => 'Escolha do provider',
                        'body' => 'Defina o provider antes de preencher os demais dados. A plataforma trata Evolution e WhatsApp Cloud API com requisitos diferentes.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => 'input[name="instance_key"]',
                        'title' => 'Identificador da instancia',
                        'body' => 'A instance key conecta a plataforma ao canal remoto e costuma ser a referencia usada nos testes e nos envios.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => 'input[name="base_url"]',
                        'title' => 'Base URL da integracao',
                        'body' => 'Essa URL sera usada para testes, disparos, webhooks e comunicacao rotineira com o provider.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => 'input[name="cloud_api_webhook_url"]',
                        'title' => 'Webhook da Cloud API',
                        'body' => 'Quando o provider for WhatsApp Cloud API, este campo orienta a URL usada para verificacao e recebimento de eventos.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#instanceConfigTabs',
                        'title' => 'Abas de configuracao avancada',
                        'body' => 'Aqui ficam mensagens automaticas, modulo interno, variaveis, IA, e-mail e os testes de notificacao do portal.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#messageTemplateProfile',
                        'title' => 'Perfil de mensagens',
                        'body' => 'O perfil de templates ajuda a partir de uma base pronta e depois personalizar os textos automaticos da instancia.',
                        'placement' => 'bottom',
                    ],
                ],
            ],
            [
                'key' => 'department-overview',
                'title' => 'Visao geral dos departamentos',
                'description' => 'Mostra como os setores organizam a fila, a hierarquia e os fluxos da instituicao.',
                'audience' => 'department_managers',
                'auto_launch' => true,
                'route_names' => ['settings.departments.index'],
                'steps' => [
                    [
                        'selector' => '.page-header',
                        'title' => 'Estrutura operacional da instituicao',
                        'body' => 'Os departamentos controlam o roteamento do atendimento, o menu inicial do cliente, horarios, SLA e regras internas.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '.page-header .btn-primary-erpro',
                        'title' => 'Criar novo departamento',
                        'body' => 'Esse cadastro e usado para novos setores, eventos temporarios, operacoes especiais e fluxos com cobranca.',
                        'placement' => 'left',
                    ],
                    [
                        'selector' => '#departmentsTableBlock',
                        'title' => 'Lista e manutencao dos setores',
                        'body' => 'A tabela mostra nome, hierarquia, setor pai, entrada direta, ordem e o atalho para editar o comportamento do departamento.',
                        'placement' => 'top',
                    ],
                ],
            ],
            [
                'key' => 'department-setup',
                'title' => 'Configuracao completa do departamento',
                'description' => 'Apresenta a estrutura do setor, horarios, SLA e recursos de cobranca.',
                'audience' => 'department_managers',
                'auto_launch' => true,
                'route_names' => ['settings.departments.create', 'settings.departments.edit'],
                'steps' => [
                    [
                        'selector' => '#department-settings-form',
                        'title' => 'Formulario base do departamento',
                        'body' => 'Aqui voce define nome, hierarquia, status, visibilidade do setor e como ele entra nos fluxos internos e externos.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => 'select[name="is_public_entry"]',
                        'title' => 'Entrada pelo menu do cliente',
                        'body' => 'Use esse campo para decidir se o setor aparece na triagem inicial do cliente ou se recebe apenas por encaminhamento.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#departmentPaymentEnabled',
                        'title' => 'Habilitacao da cobranca',
                        'body' => 'Essa opcao libera o fluxo de cobranca do departamento, voltado para eventos, inscricoes, taxas e produtos vendidos no atendimento.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#departmentPaymentProvider',
                        'title' => 'Provider e validacao',
                        'body' => 'Escolha o provider de pagamento e depois valide a comunicacao antes de abrir cobrancas em producao.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#paymentProductsContainer',
                        'title' => 'Produtos exibidos ao cliente',
                        'body' => 'Os produtos cadastrados aqui podem aparecer no submenu do departamento e orientar a compra antes mesmo da interacao manual do atendente.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => 'textarea[name="initial_message"]',
                        'title' => 'Mensagem inicial do departamento',
                        'body' => 'Use este campo para enviar uma mensagem geral quando o atendimento entrar no setor, sem depender da cobranca ou da mensagem da instancia.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => 'input[name="sla_department_first_response_minutes"]',
                        'title' => 'SLA e horario operacional',
                        'body' => 'Os prazos de primeira resposta e a configuracao de horarios alimentam relatorios, alertas e a leitura da saude do atendimento.',
                        'placement' => 'bottom',
                    ],
                ],
            ],
            [
                'key' => 'reports-overview',
                'title' => 'Leitura de relatorios e SLA',
                'description' => 'Mostra como interpretar a saude operacional e os gargalos da fila.',
                'audience' => 'report_viewers',
                'auto_launch' => true,
                'route_names' => ['reports.index'],
                'steps' => [
                    [
                        'selector' => '#reportsFilterCard',
                        'title' => 'Recorte analitico',
                        'body' => 'Aqui voce define datas, departamentos, atendentes, situacao e tipo do atendimento para montar o recorte do relatorio.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#reportsKpiGrid',
                        'title' => 'KPIs principais',
                        'body' => 'Esses cards mostram saude do SLA, atrasos, risco, produtividade, mensagens e consumo tecnico do periodo.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#reportsCriticalList',
                        'title' => 'Fila critica',
                        'body' => 'Essa lista ajuda a priorizar os casos mais sensiveis, com destaque para atrasos, risco de SLA e atendimentos sem responsavel.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '.reports-side-stack',
                        'title' => 'Leitura complementar',
                        'body' => 'Os blocos laterais ajudam a entender a origem dos atendimentos, cobertura operacional e distribuicao do trabalho.',
                        'placement' => 'left',
                    ],
                ],
            ],
            [
                'key' => 'help-center-overview',
                'title' => 'Como usar a Central de Ajuda',
                'description' => 'Apresenta a documentacao funcional da plataforma.',
                'audience' => 'all',
                'auto_launch' => true,
                'route_names' => ['help.index'],
                'steps' => [
                    [
                        'selector' => '#helpSummaryBlock',
                        'title' => 'Sumario por tema',
                        'body' => 'Use esse menu para navegar rapidamente entre atendimento, cadastros, relatorios, departamentos, notificacoes e boas praticas.',
                        'placement' => 'right',
                    ],
                    [
                        'selector' => '#helpContentBlock',
                        'title' => 'Documentacao funcional',
                        'body' => 'Esta area detalha as telas e fluxos da plataforma com foco operacional. Ela pode servir como apoio ao onboarding da equipe.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#central-whatsapp',
                        'title' => 'Ajuda por fluxo de atendimento',
                        'body' => 'Os capitulos descrevem o comportamento da central, da conversa, dos chamados, dos anexos e dos modulos administrativos.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '#operacao',
                        'title' => 'Rotina recomendada',
                        'body' => 'A secao de rotina operacional resume a ordem sugerida para configurar a plataforma e operar a fila com consistencia.',
                        'placement' => 'top',
                    ],
                ],
            ],
            [
                'key' => 'notifications-overview',
                'title' => 'Notificacoes internas do portal',
                'description' => 'Explica como acompanhar avisos e eventos importantes.',
                'audience' => 'all',
                'auto_launch' => true,
                'route_names' => ['notifications.index'],
                'steps' => [
                    [
                        'selector' => '#portalNotificationsButton',
                        'title' => 'Sino do topo',
                        'body' => 'Esse atalho aparece no topo da plataforma e concentra avisos rapidos, contagem de nao lidos e acesso ao historico recente.',
                        'placement' => 'bottom',
                    ],
                    [
                        'selector' => '#notificationsListBlock',
                        'title' => 'Historico de notificacoes',
                        'body' => 'Nesta tela voce acompanha transferencias, novos atendimentos, eventos internos e outros alertas emitidos pelo sistema.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '.page-header form',
                        'title' => 'Marcar tudo como lido',
                        'body' => 'Use essa acao quando quiser limpar o backlog visual de avisos ja tratados pela equipe.',
                        'placement' => 'left',
                    ],
                ],
            ],
            [
                'key' => 'profile-overview',
                'title' => 'Configuracao do meu perfil',
                'description' => 'Mostra os dados pessoais e a disponibilidade operacional do usuario.',
                'audience' => 'all',
                'auto_launch' => true,
                'route_names' => ['profile.edit'],
                'steps' => [
                    [
                        'selector' => '#profileSettingsForm',
                        'title' => 'Dados basicos e acesso',
                        'body' => 'Aqui voce atualiza nome, e-mail, WhatsApp para notificacoes e senha da conta.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '.js-profile-day-intervals',
                        'title' => 'Disponibilidade do atendente',
                        'body' => 'Os intervalos por dia ajudam a representar disponibilidade operacional e apoiar notificacoes por transferencia.',
                        'placement' => 'top',
                    ],
                    [
                        'selector' => '.js-profile-add-interval',
                        'title' => 'Mais de um horario por dia',
                        'body' => 'Se o usuario trabalha em turnos, pode cadastrar mais de um intervalo no mesmo dia sem perder o controle da agenda.',
                        'placement' => 'bottom',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tutorialsForRoute(User $user, ?string $routeName): array
    {
        if (! $routeName) {
            return [];
        }

        return array_values(array_filter(
            $this->all(),
            fn (array $tutorial) => in_array($routeName, $tutorial['route_names'], true)
                && $this->userMatchesAudience($user, (string) ($tutorial['audience'] ?? 'all'))
        ));
    }

    public function find(string $tutorialKey): ?array
    {
        foreach ($this->all() as $tutorial) {
            if (($tutorial['key'] ?? null) === $tutorialKey) {
                return $tutorial;
            }
        }

        return null;
    }

    private function userMatchesAudience(User $user, string $audience): bool
    {
        return match ($audience) {
            'all' => true,
            'instance_managers' => $user->canManageWhatsappInstances(),
            'department_managers' => $user->canManageDepartmentVariables(),
            'conversation_operators' => ! $user->isViewer(),
            'report_viewers' => $user->canAccessReports(),
            default => $user->isAdmin(),
        };
    }
}
