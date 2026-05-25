@extends('layouts.painel')
@section('title', 'Ajuda')

@section('content')
<div class="page-header">
    <div>
        <h1>Central de Ajuda</h1>
        <p>Manual completo de configuração, uso operacional e boas práticas da central de atendimento.</p>
    </div>
    <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar para atendimento
    </a>
</div>

<div class="chat-shell" style="grid-template-columns:minmax(220px,260px) minmax(0,1fr);">
    <aside class="erpro-card">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;margin-bottom:12px;">
            <i class="bi bi-journal-text"></i> Sumário
        </div>
        <div class="conversation-mini-list">
            <a href="#visao-geral" class="conversation-mini-item active">Visão geral</a>
            <a href="#primeiros-passos" class="conversation-mini-item">Primeiros passos</a>
            <a href="#departamentos" class="conversation-mini-item">Departamentos e hierarquia</a>
            <a href="#atendentes" class="conversation-mini-item">Atendentes e perfis</a>
            <a href="#contatos" class="conversation-mini-item">Contatos, alunos e tags</a>
            <a href="#automacoes" class="conversation-mini-item">Automações do WhatsApp</a>
            <a href="#interno" class="conversation-mini-item">Solicitações internas e chamados</a>
            <a href="#transferencias" class="conversation-mini-item">Transferências e notificações</a>
            <a href="#relatorios-sla" class="conversation-mini-item">Relatórios e SLA</a>
            <a href="#acessos" class="conversation-mini-item">E-mail, notificações e senha</a>
            <a href="#anexos" class="conversation-mini-item">Anexos</a>
            <a href="#producao" class="conversation-mini-item">Produção e métricas</a>
            <a href="#operacao" class="conversation-mini-item">Operação diária</a>
            <a href="#boas-praticas" class="conversation-mini-item">Boas práticas</a>
        </div>
    </aside>

    <section class="erpro-card">
        <section id="visao-geral" style="margin-bottom:24px;">
            <h2 style="font-size:20px;font-weight:700;margin-bottom:8px;">Visão geral</h2>
            <p style="color:#475569;line-height:1.7;">A central organiza o atendimento recebido no WhatsApp por departamentos, atendentes, horários, contatos e histórico segmentado por hierarquia. O objetivo é permitir que cada equipe veja apenas o que precisa, com rastreabilidade de transferências, anexos e automações.</p>
        </section>

        <section id="primeiros-passos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Primeiros passos</h2>
            <ol style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Cadastre a empresa em <strong>Configurações &gt; Empresa</strong>.</li>
                <li>Cadastre a instância do WhatsApp em <strong>Configurações &gt; Instâncias WhatsApp</strong>.</li>
                <li>Monte a estrutura em <strong>Cadastros &gt; Departamentos</strong>.</li>
                <li>Cadastre os usuários em <strong>Cadastros &gt; Atendentes</strong>.</li>
                <li>Defina horários de departamentos e atendentes.</li>
                <li>Revise automações e mensagens padrão da instância.</li>
            </ol>
        </section>

        <section id="departamentos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Departamentos e hierarquia</h2>
            <p style="color:#475569;line-height:1.7;">Cada departamento representa um setor real da operação. O campo <strong>Departamento pai</strong> define quem responde para quem. O campo <strong>Hierarquia / área</strong> funciona como grupo organizacional.</p>
            <div class="alert-erpro alert-warning-erpro" style="margin-top:10px;">
                <i class="bi bi-diagram-3"></i>
                Departamentos marcados como <strong>Aparece no menu do cliente = Não</strong> não entram na triagem inicial e só recebem atendimentos por encaminhamento interno.
            </div>
        </section>

        <section id="atendentes" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Atendentes, perfis e horários</h2>
            <p style="color:#475569;line-height:1.7;">O perfil do sistema controla o alcance global do usuário. O vínculo com departamentos define onde ele atua, seu papel naquele setor, o cargo e o nível hierárquico. Os horários do atendente aceitam múltiplos intervalos por dia.</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li><strong>Administrador</strong>: acesso total.</li>
                <li><strong>Gestor</strong>: visão gerencial ampla.</li>
                <li><strong>Responsável</strong>: liderança de setor.</li>
                <li><strong>Atendente</strong>: operação diária.</li>
                <li><strong>Visualizador</strong>: acesso sem resposta.</li>
            </ul>
        </section>

        <section id="contatos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Contatos, alunos, turmas e tags</h2>
            <p style="color:#475569;line-height:1.7;">Os contatos podem representar alunos, responsáveis, candidatos, interessados, fornecedores e outros perfis. Eles podem ser vinculados a alunos, turmas e tags para enriquecer o atendimento e melhorar a triagem.</p>
            <p style="color:#475569;line-height:1.7;">Na tela do atendimento, o contato pode ser editado diretamente, inclusive com relação a alunos e turmas vinculadas.</p>
        </section>

        <section id="automacoes" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Automações do WhatsApp</h2>
            <p style="color:#475569;line-height:1.7;">Cada instância pode ter mensagem inicial, mensagem de encerramento, menu de departamentos na reabertura, roteamento por palavra-chave e variáveis dinâmicas. As mensagens podem usar dados como nome do contato, nome da organização e departamento.</p>
        </section>

        <section id="interno" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Solicitações internas e chamados</h2>
            <p style="color:#475569;line-height:1.7;">A plataforma agora possui dois fluxos internos pelo portal. A <strong>Solicitação interna</strong> serve para comunicações operacionais entre setores, como RH, Secretaria e Coordenação. O <strong>Chamado / ticket</strong> serve para filas especializadas, como TI, Suporte, Infraestrutura ou Help Desk.</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Os usuários podem abrir uma nova demanda em <strong>Nova solicitação interna</strong>.</li>
                <li>Ao escolher <strong>Solicitação interna</strong>, o sistema mostra apenas departamentos habilitados para atendimento interno direto.</li>
                <li>Ao escolher <strong>Chamado / ticket</strong>, o sistema mostra apenas departamentos marcados como módulo de chamados.</li>
                <li>O menu <strong>Chamados</strong> fica visível apenas para administradores, gestores e usuários vinculados a departamentos habilitados para tickets.</li>
                <li>O solicitante acompanha a conversa pela mesma central, sem precisar usar o WhatsApp pessoal.</li>
                <li>Se o departamento tiver um <strong>e-mail do departamento</strong> cadastrado, as solicitações internas e chamados também podem ser encaminhados por e-mail para esse setor.</li>
            </ul>
            <div class="alert-erpro alert-warning-erpro" style="margin-top:10px;">
                <i class="bi bi-ticket-perforated"></i>
                Para um setor aparecer no módulo de chamados, marque <strong>Departamento do módulo de chamados = Sim</strong> no cadastro do departamento.
            </div>
        </section>

        <section id="transferencias" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Transferências e notificações</h2>
            <p style="color:#475569;line-height:1.7;">Ao encaminhar para um departamento, a conversa volta para a fila do setor e a notificação por WhatsApp vai para responsáveis ou gestores ativos dentro do horário. Ao transferir para um atendente específico, somente esse usuário recebe o aviso.</p>
        </section>

        <section id="relatorios-sla" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Relatórios e SLA</h2>
            <p style="color:#475569;line-height:1.7;">O módulo de <strong>Relatórios e SLA</strong> consolida os principais atrasos operacionais da central. Os prazos são configurados por departamento e podem cobrir:</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>primeira resposta do departamento;</li>
                <li>primeira resposta do atendente responsável;</li>
                <li>momento para avisar o responsável do departamento;</li>
                <li>momento para avisar o atendente atribuído.</li>
            </ul>
            <p style="color:#475569;line-height:1.7;">No relatório, você consegue identificar conversas no prazo, em risco e atrasadas, além de um resumo por departamento.</p>
            <p style="color:#475569;line-height:1.7;">O projeto também possui um roadmap detalhado de analytics em <a href="{{ route('help.reports-roadmap') }}">Roadmap de Relatórios</a>, com backlog por fase, objetivos, filtros, métricas e visual sugerido.</p>
        </section>

        <section id="acessos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">E-mail, notificacoes e redefinicao de senha</h2>
            <p style="color:#475569;line-height:1.7;">As notificações internas do portal ficam no sino do topo da tela, sem criar um módulo próprio na barra lateral. Cada usuário pode abrir a central de notificações por esse atalho e marcar avisos como lidos.</p>
            <p style="color:#475569;line-height:1.7;">Na configuração da instância WhatsApp, existe a seção <strong>E-mail (Brevo)</strong>. Nela você pode habilitar o envio de e-mails, escolher entre <strong>SMTP</strong> ou <strong>API</strong>, informar remetente, credenciais, <strong>URL da API</strong> e fazer um teste de envio.</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Quando um atendente novo é cadastrado, ele recebe um e-mail com o acesso e um link para definir sua senha.</li>
                <li>Na tela de login, o usuário pode usar <strong>Esqueci minha senha</strong> para receber um novo link de redefinição.</li>
                <li>Se não houver uma instância ativa com e-mail configurado, o sistema usa o mailer padrão da aplicação como contingência.</li>
            </ul>
        </section>

        <section id="anexos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Anexos</h2>
            <p style="color:#475569;line-height:1.7;">Imagens, documentos, áudios e vídeos ficam armazenados no servidor e podem ser vistos no histórico da conversa e no portal de anexos. A visibilidade segue a mesma regra de hierarquia dos atendimentos.</p>
        </section>

        <section id="producao" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Produção, seed e métricas técnicas</h2>
            <p style="color:#475569;line-height:1.7;">Administradores possuem uma tela técnica em <strong>Configurações &gt; Métrica do servidor</strong>, com acompanhamento em tempo real de banco, memória PHP, disco e ambiente. O diagnóstico de publicação também está disponível em <a href="{{ route('help.production-readiness') }}">Diagnóstico de Produção</a>.</p>
        </section>

        <section id="operacao" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Operação diária</h2>
            <ol style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Abra a central e filtre por aguardando, minhas conversas, interno portal, tickets, sem responsável, fora do horário ou departamento.</li>
                <li>Assuma o atendimento quando ele estiver na sua fila.</li>
                <li>Responda, anexe arquivos e atualize o cadastro do contato se necessário.</li>
                <li>Transfira quando o tema exigir outro setor ou especialista.</li>
                <li>Encerre ao concluir e acompanhe nova triagem quando o cliente voltar.</li>
            </ol>
        </section>

        <section id="boas-praticas">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Boas práticas</h2>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Mantenha os horários atualizados para evitar notificações fora do expediente.</li>
                <li>Use tags e vínculos com alunos para dar contexto ao atendimento.</li>
                <li>Evite dar perfil de administrador para quem não precisa.</li>
                <li>Use departamentos internos para setores que não devem aparecer ao cliente.</li>
                <li>Revise periodicamente mensagens automáticas, variáveis e anexos armazenados.</li>
            </ul>
        </section>
    </section>
</div>
@endsection
