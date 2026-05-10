@extends('layouts.painel')
@section('title', 'Ajuda')

@section('content')
<div class="page-header">
    <div>
        <h1>Central de Ajuda</h1>
        <p>Manual completo de configuracao, uso operacional e boas praticas da central de atendimento.</p>
    </div>
    <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar para atendimento
    </a>
</div>

<div class="chat-shell" style="grid-template-columns:minmax(220px,260px) minmax(0,1fr);">
    <aside class="erpro-card">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;margin-bottom:12px;">
            <i class="bi bi-journal-text"></i> Sumario
        </div>
        <div class="conversation-mini-list">
            <a href="#visao-geral" class="conversation-mini-item active">Visao geral</a>
            <a href="#primeiros-passos" class="conversation-mini-item">Primeiros passos</a>
            <a href="#departamentos" class="conversation-mini-item">Departamentos e hierarquia</a>
            <a href="#atendentes" class="conversation-mini-item">Atendentes e perfis</a>
            <a href="#contatos" class="conversation-mini-item">Contatos, alunos e tags</a>
            <a href="#automacoes" class="conversation-mini-item">Automacoes do WhatsApp</a>
            <a href="#interno" class="conversation-mini-item">Solicitacoes internas e chamados</a>
            <a href="#transferencias" class="conversation-mini-item">Transferencias e notificacoes</a>
            <a href="#relatorios-sla" class="conversation-mini-item">Relatorios e SLA</a>
            <a href="#acessos" class="conversation-mini-item">E-mail, notificacoes e senha</a>
            <a href="#anexos" class="conversation-mini-item">Anexos</a>
            <a href="#producao" class="conversation-mini-item">Producao e metricas</a>
            <a href="#operacao" class="conversation-mini-item">Operacao diaria</a>
            <a href="#boas-praticas" class="conversation-mini-item">Boas praticas</a>
        </div>
    </aside>

    <section class="erpro-card">
        <section id="visao-geral" style="margin-bottom:24px;">
            <h2 style="font-size:20px;font-weight:700;margin-bottom:8px;">Visao geral</h2>
            <p style="color:#475569;line-height:1.7;">A central organiza o atendimento recebido no WhatsApp por departamentos, atendentes, horarios, contatos e historico segmentado por hierarquia. O objetivo e permitir que cada equipe veja apenas o que precisa, com rastreabilidade de transferencias, anexos e automacoes.</p>
        </section>

        <section id="primeiros-passos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Primeiros passos</h2>
            <ol style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Cadastre a empresa em <strong>Configuracoes &gt; Empresa</strong>.</li>
                <li>Cadastre a instancia do WhatsApp em <strong>Configuracoes &gt; Instancias WhatsApp</strong>.</li>
                <li>Monte a estrutura em <strong>Cadastros &gt; Departamentos</strong>.</li>
                <li>Cadastre os usuarios em <strong>Cadastros &gt; Atendentes</strong>.</li>
                <li>Defina horarios de departamentos e atendentes.</li>
                <li>Revise automacoes e mensagens padrao da instancia.</li>
            </ol>
        </section>

        <section id="departamentos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Departamentos e hierarquia</h2>
            <p style="color:#475569;line-height:1.7;">Cada departamento representa um setor real da operacao. O campo <strong>Departamento pai</strong> define quem responde para quem. O campo <strong>Hierarquia / area</strong> funciona como grupo organizacional.</p>
            <div class="alert-erpro alert-warning-erpro" style="margin-top:10px;">
                <i class="bi bi-diagram-3"></i>
                Departamentos marcados como <strong>Aparece no menu do cliente = Nao</strong> nao entram na triagem inicial e so recebem atendimentos por encaminhamento interno.
            </div>
        </section>

        <section id="atendentes" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Atendentes, perfis e horarios</h2>
            <p style="color:#475569;line-height:1.7;">O perfil do sistema controla o alcance global do usuario. O vinculo com departamentos define onde ele atua, seu papel naquele setor, o cargo e o nivel hierarquico. Os horarios do atendente aceitam multiplos intervalos por dia.</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li><strong>Administrador</strong>: acesso total.</li>
                <li><strong>Gestor</strong>: visao gerencial ampla.</li>
                <li><strong>Responsavel</strong>: lideranca de setor.</li>
                <li><strong>Atendente</strong>: operacao diaria.</li>
                <li><strong>Visualizador</strong>: acesso sem resposta.</li>
            </ul>
        </section>

        <section id="contatos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Contatos, alunos, turmas e tags</h2>
            <p style="color:#475569;line-height:1.7;">Os contatos podem representar alunos, responsaveis, candidatos, interessados, fornecedores e outros perfis. Eles podem ser vinculados a alunos, turmas e tags para enriquecer o atendimento e melhorar a triagem.</p>
            <p style="color:#475569;line-height:1.7;">Na tela do atendimento, o contato pode ser editado diretamente, inclusive com relacao a alunos e turmas vinculadas.</p>
        </section>

        <section id="automacoes" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Automacoes do WhatsApp</h2>
            <p style="color:#475569;line-height:1.7;">Cada instancia pode ter mensagem inicial, mensagem de encerramento, menu de departamentos na reabertura, roteamento por palavra-chave e variaveis dinamicas. As mensagens podem usar dados como nome do contato, nome da organizacao e departamento.</p>
        </section>

        <section id="interno" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Solicitacoes internas e chamados</h2>
            <p style="color:#475569;line-height:1.7;">A plataforma agora possui dois fluxos internos pelo portal. A <strong>Solicitacao interna</strong> serve para comunicacoes operacionais entre setores, como RH, Secretaria e Coordenacao. O <strong>Chamado / ticket</strong> serve para filas especializadas, como TI, Suporte, Infraestrutura ou Help Desk.</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Os usuarios podem abrir uma nova demanda em <strong>Nova solicitacao interna</strong>.</li>
                <li>Ao escolher <strong>Solicitacao interna</strong>, o sistema mostra apenas departamentos habilitados para atendimento interno direto.</li>
                <li>Ao escolher <strong>Chamado / ticket</strong>, o sistema mostra apenas departamentos marcados como modulo de chamados.</li>
                <li>O menu <strong>Chamados</strong> fica visivel apenas para administradores, gestores e usuarios vinculados a departamentos habilitados para tickets.</li>
                <li>O solicitante acompanha a conversa pela mesma central, sem precisar usar o WhatsApp pessoal.</li>
                <li>Se o departamento tiver um <strong>e-mail do departamento</strong> cadastrado, as solicitacoes internas e chamados tambem podem ser encaminhados por e-mail para esse setor.</li>
            </ul>
            <div class="alert-erpro alert-warning-erpro" style="margin-top:10px;">
                <i class="bi bi-ticket-perforated"></i>
                Para um setor aparecer no modulo de chamados, marque <strong>Departamento do modulo de chamados = Sim</strong> no cadastro do departamento.
            </div>
        </section>

        <section id="transferencias" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Transferencias e notificacoes</h2>
            <p style="color:#475569;line-height:1.7;">Ao encaminhar para um departamento, a conversa volta para a fila do setor e a notificacao por WhatsApp vai para responsaveis ou gestores ativos dentro do horario. Ao transferir para um atendente especifico, somente esse usuario recebe o aviso.</p>
        </section>

        <section id="relatorios-sla" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Relatorios e SLA</h2>
            <p style="color:#475569;line-height:1.7;">O modulo de <strong>Relatorios e SLA</strong> consolida os principais atrasos operacionais da central. Os prazos sao configurados por departamento e podem cobrir:</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>primeira resposta do departamento;</li>
                <li>primeira resposta do atendente responsavel;</li>
                <li>momento para avisar o responsavel do departamento;</li>
                <li>momento para avisar o atendente atribuido.</li>
            </ul>
            <p style="color:#475569;line-height:1.7;">No relatorio, voce consegue identificar conversas no prazo, em risco e atrasadas, alem de um resumo por departamento.</p>
            <p style="color:#475569;line-height:1.7;">O projeto tambem possui um roadmap detalhado de analytics em <a href="{{ route('help.reports-roadmap') }}">Roadmap de Relatorios</a>, com backlog por fase, objetivos, filtros, metricas e visual sugerido.</p>
        </section>

        <section id="acessos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">E-mail, notificacoes e redefinicao de senha</h2>
            <p style="color:#475569;line-height:1.7;">As notificacoes internas do portal ficam no sino do topo da tela, sem criar um modulo proprio na barra lateral. Cada usuario pode abrir a central de notificacoes por esse atalho e marcar avisos como lidos.</p>
            <p style="color:#475569;line-height:1.7;">Na configuracao da instancia WhatsApp, existe a secao <strong>E-mail (Brevo)</strong>. Nela voce pode habilitar o envio de e-mails, escolher entre <strong>SMTP</strong> ou <strong>API</strong>, informar remetente, credenciais, <strong>URL da API</strong> e fazer um teste de envio.</p>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Quando um atendente novo e cadastrado, ele recebe um e-mail com o acesso e um link para definir sua senha.</li>
                <li>Na tela de login, o usuario pode usar <strong>Esqueci minha senha</strong> para receber um novo link de redefinicao.</li>
                <li>Se nao houver uma instancia ativa com e-mail configurado, o sistema usa o mailer padrao da aplicacao como contingencia.</li>
            </ul>
        </section>

        <section id="anexos" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Anexos</h2>
            <p style="color:#475569;line-height:1.7;">Imagens, documentos, audios e videos ficam armazenados no servidor e podem ser vistos no historico da conversa e no portal de anexos. A visibilidade segue a mesma regra de hierarquia dos atendimentos.</p>
        </section>

        <section id="producao" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Producao, seed e metricas tecnicas</h2>
            <p style="color:#475569;line-height:1.7;">Administradores possuem uma tela tecnica em <strong>Configuracoes &gt; Metrica do servidor</strong>, com acompanhamento em tempo real de banco, memoria PHP, disco e ambiente. O diagnostico de publicacao tambem esta disponivel em <a href="{{ route('help.production-readiness') }}">Diagnostico de Producao</a>.</p>
        </section>

        <section id="operacao" style="margin-bottom:24px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Operacao diaria</h2>
            <ol style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Abra a central e filtre por aguardando, minhas conversas, interno portal, tickets, sem responsavel, fora do horario ou departamento.</li>
                <li>Assuma o atendimento quando ele estiver na sua fila.</li>
                <li>Responda, anexe arquivos e atualize o cadastro do contato se necessario.</li>
                <li>Transfira quando o tema exigir outro setor ou especialista.</li>
                <li>Encerre ao concluir e acompanhe nova triagem quando o cliente voltar.</li>
            </ol>
        </section>

        <section id="boas-praticas">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Boas praticas</h2>
            <ul style="padding-left:18px;line-height:1.8;color:#475569;">
                <li>Mantenha os horarios atualizados para evitar notificacoes fora do expediente.</li>
                <li>Use tags e vinculos com alunos para dar contexto ao atendimento.</li>
                <li>Evite dar perfil de administrador para quem nao precisa.</li>
                <li>Use departamentos internos para setores que nao devem aparecer ao cliente.</li>
                <li>Revise periodicamente mensagens automaticas, variaveis e anexos armazenados.</li>
            </ul>
        </section>
    </section>
</div>
@endsection
