@extends('layouts.painel')
@section('title', 'Ajuda')

@section('content')
<div class="page-header">
    <div>
        <h1>Central de Ajuda</h1>
        <p>Documentacao funcional do sistema, revisada por tela, por fluxo e pelas funcionalidades mais recentes.</p>
    </div>
    <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar para atendimento
    </a>
</div>

<div class="chat-shell" style="grid-template-columns:minmax(240px,280px) minmax(0,1fr);">
    <aside id="helpSummaryBlock" class="erpro-card">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;margin-bottom:12px;">
            <i class="bi bi-journal-text"></i> Sumario
        </div>
        <div class="conversation-mini-list">
            <a href="#visao-geral" class="conversation-mini-item active">Visao geral</a>
            @if(!empty($tutorialTrails))
                <a href="#trilhas-perfil" class="conversation-mini-item">Trilhas por perfil</a>
            @endif
            <a href="#mapa-telas" class="conversation-mini-item">Mapa de telas</a>
            <a href="#central-whatsapp" class="conversation-mini-item">Central WhatsApp</a>
            <a href="#conversa" class="conversation-mini-item">Tela da conversa</a>
            <a href="#interno" class="conversation-mini-item">Solicitacoes internas</a>
            <a href="#tickets" class="conversation-mini-item">Chamados e inventario</a>
            <a href="#anexos" class="conversation-mini-item">Portal de anexos</a>
            <a href="#relatorios" class="conversation-mini-item">Relatorios e SLA</a>
            <a href="#cadastros" class="conversation-mini-item">Cadastros</a>
            <a href="#departamentos" class="conversation-mini-item">Departamentos</a>
            <a href="#instancias" class="conversation-mini-item">Instancias WhatsApp</a>
            <a href="#templates" class="conversation-mini-item">Templates e variaveis</a>
            <a href="#privacidade" class="conversation-mini-item">LGPD e privacidade</a>
            <a href="#notificacoes" class="conversation-mini-item">Notificacoes</a>
            <a href="#perfil" class="conversation-mini-item">Perfil e acesso</a>
            <a href="#operacao" class="conversation-mini-item">Rotina operacional</a>
            <a href="#boas-praticas" class="conversation-mini-item">Boas praticas</a>
        </div>
    </aside>

    <section id="helpContentBlock" class="erpro-card">
        <section id="visao-geral" style="margin-bottom:26px;">
            <h2 style="font-size:20px;font-weight:700;margin-bottom:8px;">Visao geral</h2>
            <p style="color:#475569;line-height:1.75;">O sistema centraliza atendimentos recebidos pelo WhatsApp, distribuindo as conversas por departamentos, atendentes, horarios e regras operacionais. Alem do atendimento externo, ele tambem cobre solicitacoes internas entre setores, chamados tecnicos, inventario, anexos, notificacoes internas e relatorios de SLA.</p>
            <p style="color:#475569;line-height:1.75;">As ultimas revisoes passaram a cobrir: fluxo interno via atalhos no WhatsApp, abertura separada de chamados, notificacoes do portal e do navegador, mensagem automatica ao cliente quando um chamado muda de status, opcao de aviso ao cliente em transferencia de departamento, tratamento de contato compartilhado no WhatsApp e criacao de contato a partir desse compartilhamento.</p>
        </section>

        @if(!empty($tutorialTrails))
            <section id="trilhas-perfil" style="margin-bottom:26px;">
                <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Trilhas guiadas por perfil</h2>
                <p style="color:#475569;line-height:1.75;">Essas trilhas agrupam os tutoriais mais relevantes para o seu perfil atual. O progresso e individual por usuario e voce pode continuar de onde parou.</p>

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;margin-top:14px;">
                    @foreach($tutorialTrails as $trail)
                        <div style="border:1px solid #dbe3f0;border-radius:18px;padding:18px;background:linear-gradient(180deg,#ffffff 0%,#f8fbff 100%);box-shadow:0 12px 30px rgba(15,23,42,.06);">
                            <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;">
                                <div>
                                    <div style="font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#2563eb;">{{ $trail['audience_label'] }}</div>
                                    <h3 style="font-size:17px;font-weight:800;margin:6px 0 4px;color:#0f172a;">{{ $trail['title'] }}</h3>
                                </div>
                                <span class="badge-erpro badge-blue">{{ $trail['completed_count'] }}/{{ $trail['total_count'] }}</span>
                            </div>

                            <p style="font-size:13px;color:#475569;line-height:1.65;margin:0 0 14px;">{{ $trail['description'] }}</p>

                            <div style="height:10px;border-radius:999px;background:#dbeafe;overflow:hidden;margin-bottom:10px;">
                                <div style="height:100%;width:{{ $trail['progress_percent'] }}%;background:linear-gradient(90deg,#2563eb 0%,#0f766e 100%);"></div>
                            </div>

                            <div style="font-size:12px;color:#64748b;margin-bottom:14px;">
                                Progresso da trilha: <strong>{{ $trail['progress_percent'] }}%</strong>
                            </div>

                            <div style="display:grid;gap:8px;margin-bottom:16px;">
                                @foreach($trail['tutorials'] as $tutorial)
                                    <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;padding:10px 12px;border:1px solid #e5e7eb;border-radius:12px;background:#fff;">
                                        <div style="min-width:0;">
                                            <div style="font-size:13px;font-weight:700;color:#0f172a;">{{ $tutorial['title'] }}</div>
                                            <div style="font-size:12px;color:#64748b;">{{ $tutorial['steps_count'] }} passo(s)</div>
                                        </div>
                                        @php
                                            $statusLabel = match ($tutorial['status']) {
                                                'completed' => 'Concluido',
                                                'in_progress' => 'Em andamento',
                                                'dismissed' => 'Fechado',
                                                default => 'Pendente',
                                            };
                                            $statusClass = match ($tutorial['status']) {
                                                'completed' => 'badge-green',
                                                'in_progress' => 'badge-blue',
                                                'dismissed' => 'badge-gray',
                                                default => 'badge-yellow',
                                            };
                                        @endphp
                                        <span class="badge-erpro {{ $statusClass }}">{{ $statusLabel }}</span>
                                    </div>
                                @endforeach
                            </div>

                            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                                @if($trail['next_tutorial_url'])
                                    <a href="{{ $trail['next_tutorial_url'] }}" class="btn-primary-erpro">
                                        <i class="bi bi-play-circle"></i> Continuar trilha
                                    </a>
                                @endif
                                <a href="#mapa-telas" class="btn-outline-erpro">
                                    <i class="bi bi-journal-text"></i> Ver mapa
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <section id="mapa-telas" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Mapa de telas</h2>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Atendimento &gt; Central WhatsApp</strong>: fila principal de conversas, filtros, nova conversa e acesso a solicitacoes internas.</li>
                <li><strong>Atendimento &gt; Chamados</strong>: lista operacional dos tickets internos.</li>
                <li><strong>Atendimento &gt; Inventario</strong>: itens tecnicos e movimentacoes ligadas aos chamados.</li>
                <li><strong>Atendimento &gt; Anexos</strong>: busca e auditoria de arquivos enviados/recebidos.</li>
                <li><strong>Atendimento &gt; Relatorios e SLA</strong>: indicadores operacionais e atrasos.</li>
                <li><strong>Cadastros</strong>: alunos, contatos, pessoas internas e atendentes.</li>
                <li><strong>Configuracoes</strong>: empresa, instancias WhatsApp, departamentos, templates, LGPD e metricas do servidor.</li>
                <li><strong>Conta e Ajuda</strong>: perfil, notificacoes e documentacao.</li>
            </ul>
        </section>

        <section id="central-whatsapp" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Central WhatsApp</h2>
            <p style="color:#475569;line-height:1.75;">A tela <strong>Central de Atendimento</strong> e o ponto principal da operacao. Ela mostra cards de status, minhas conversas, lista paginada e filtros por busca, situacao e departamento.</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Nova conversa</strong>: inicia um atendimento ativo a partir de uma instancia WhatsApp, departamento, contato existente ou telefone informado na hora.</li>
                <li><strong>Preenchimento automatico de telefone</strong>: se o numero for brasileiro e vier sem DDI, o sistema completa com <code>55</code>.</li>
                <li><strong>Nova solicitacao interna</strong>: abre o formulario de demanda interna ou chamado tecnico.</li>
                <li><strong>Atualizacao automatica</strong>: a lista e os cards tentam se atualizar periodicamente sem interromper o operador.</li>
                <li><strong>Filtros principais</strong>: todos, meus atendimentos, aguardando, abertas, encerradas, interno portal, externo, chamados/tickets, sem responsavel e fora do horario.</li>
            </ul>
            <div class="alert-erpro alert-info-erpro" style="margin-top:10px;">
                <i class="bi bi-telephone-forward"></i>
                Mensagens externas novas nao reutilizam mais conversas de chamado. Isso evita que um ticket antigo altere departamento ou contexto ao receber nova demanda do mesmo contato.
            </div>
        </section>

        <section id="conversa" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Conversa / atendimento</h2>
            <p style="color:#475569;line-height:1.75;">A tela individual da conversa concentra historico, resposta, contato, anexos, atribuicao, transferencia e encerramento.</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Assumir atendimento</strong>: atribui a conversa para o operador atual quando ela esta na fila.</li>
                <li><strong>Responder</strong>: aceita texto, anexos e templates manuais. Variaveis podem ser usadas com <code>/</code>.</li>
                <li><strong>Editar contato</strong>: atualiza nome, telefone, email, documento, vinculos com alunos/turmas e tags.</li>
                <li><strong>Transferir para departamento</strong>: remove a atribuicao atual e devolve a conversa para a fila do setor destino.</li>
                <li><strong>Transferir para atendente</strong>: atribui diretamente para um operador do departamento atual.</li>
                <li><strong>Atribuir para mim</strong>: quando o destino e o proprio usuario logado, o sistema trata como autoatribuicao valida e nao gera erro <code>422</code>.</li>
                <li><strong>Encerrar</strong>: fecha a conversa e limpa estados transitorios do fluxo interno para nao contaminar atendimentos futuros.</li>
                <li><strong>Reabrir</strong>: reabre manualmente uma conversa ja encerrada.</li>
            </ul>
            <p style="color:#475569;line-height:1.75;">Quando o cliente compartilha um contato pelo WhatsApp, a mensagem agora aparece como <strong>Contato compartilhado</strong>, com nome e telefone extraidos. O card da mensagem traz o botao <strong>Criar contato</strong>, que cria ou atualiza o cadastro a partir do numero compartilhado.</p>
        </section>

        <section id="interno" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Nova solicitacao interna</h2>
            <p style="color:#475569;line-height:1.75;">Essa tela foi separada em dois modos:</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Solicitacao interna</strong>: conversa administrativa entre setores.</li>
                <li><strong>Chamado / ticket</strong>: fila tecnica para departamentos habilitados como modulo de chamados.</li>
            </ul>
            <p style="color:#475569;line-height:1.75;">Quando o tipo e <strong>Chamado / ticket</strong>, a tela muda dinamicamente e exige os campos <strong>Ambiente / local</strong> e opcionalmente <strong>Equipamento / etiqueta</strong>. Esses dados ficam gravados no ticket e visiveis depois no modulo de chamados.</p>
            <p style="color:#475569;line-height:1.75;">No WhatsApp, o fluxo interno pode ser iniciado por atalhos como <code>/etec</code>, <code>/interno</code> e <code>/professor</code>, desde que o modulo interno esteja ativo na instancia.</p>
        </section>

        <section id="tickets" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Telas: Chamados e inventario</h2>
            <p style="color:#475569;line-height:1.75;">O modulo de chamados lista apenas conversas classificadas como ticket. Tickets vindos do WhatsApp e do portal agora aparecem da mesma forma na central, mesmo que tenham sido criados em conversas ja existentes do contato.</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Central de chamados</strong>: filtros por status e departamento, resumo por quantidade e acesso rapido para operar o ticket ou abrir a conversa.</li>
                <li><strong>Tela do chamado</strong>: mostra referencia, departamento, solicitante, ambiente/local, equipamento/etiqueta, descricao tecnica, status, prioridade e historico.</li>
                <li><strong>Atualizar status</strong>: ao alterar o status, o cliente pode receber mensagem automatica no WhatsApp com o novo estado e observacao operacional.</li>
                <li><strong>Baixa de estoque</strong>: associa pecas e consumiveis ao ticket, abatendo saldo do inventario tecnico.</li>
                <li><strong>Inventario tecnico</strong>: cadastro de itens, saldo atual, estoque minimo, status e historico de movimentacoes.</li>
            </ul>
        </section>

        <section id="anexos" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Portal de anexos</h2>
            <p style="color:#475569;line-height:1.75;">Permite localizar imagens, documentos, audios e videos por nome, contato, telefone, tipo, departamento, atendente e intervalo de datas. A visibilidade segue a mesma hierarquia das conversas.</p>
            <p style="color:#475569;line-height:1.75;">Cada linha mostra o arquivo, cliente, contexto, direcao de trafego e acoes para abrir, baixar ou ir para a conversa de origem.</p>
        </section>

        <section id="relatorios" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Relatorios e SLA</h2>
            <p style="color:#475569;line-height:1.75;">Consolida visao operacional de fila, tempos de resposta, atrasos e cobertura por departamento. O backlog detalhado continua disponivel em <a href="{{ route('help.reports-roadmap') }}">Roadmap de Relatorios</a>.</p>
        </section>

        <section id="cadastros" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Telas: Cadastros</h2>
            <p style="color:#475569;line-height:1.75;"><strong>Contatos</strong>: lista e manutencao de responsaveis, leads, colaboradores e outros perfis. Permite editar, inativar, reativar, excluir quando sem historico e anonimizar para LGPD.</p>
            <p style="color:#475569;line-height:1.75;"><strong>Novo contato / editar contato</strong>: aceita nome, telefone, tipo, email, documento, foto, relacionamento, status, tags, alunos, turmas, observacoes e criacao rapida de alunos/turmas/tags.</p>
            <p style="color:#475569;line-height:1.75;"><strong>Alunos</strong>, <strong>Pessoas internas</strong> e <strong>Atendentes</strong> seguem a mesma logica de cadastro administrativo e alimentam os demais modulos.</p>
            <p style="color:#475569;line-height:1.75;">No cadastro de atendentes, o telefone tambem aceita numero local brasileiro sem DDI e o sistema normaliza para <code>55</code>.</p>
        </section>

        <section id="departamentos" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Departamentos</h2>
            <p style="color:#475569;line-height:1.75;">O cadastro de departamentos controla menu publico, hierarquia, horario, SLA e funcoes especiais de cada setor.</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Aparece no menu do cliente</strong>: define se entra na triagem inicial externa.</li>
                <li><strong>Entrada interna</strong>: habilita o setor para solicitacoes internas pelo portal.</li>
                <li><strong>Departamento do modulo de chamados</strong>: habilita o setor para tickets tecnicos.</li>
                <li><strong>E-mail do departamento</strong>: usado em notificacoes internas por e-mail quando configurado.</li>
            </ul>
        </section>

        <section id="instancias" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Telas: Instancias WhatsApp</h2>
            <p style="color:#475569;line-height:1.75;">A lista de instancias mostra nome, provider, chave da instancia, telefone, status e se esta ativa. A tela de edicao concentra praticamente todas as automacoes do canal.</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Teste de conexao</strong>: valida a comunicacao com a Evolution Go.</li>
                <li><strong>Mensagens automaticas</strong>: saudacao inicial, encerramento e menu de departamentos apos reabertura.</li>
                <li><strong>Atendimento interno</strong>: ativa o modulo interno, mensagens de matricula, menu interno e confirmacao.</li>
                <li><strong>Transferencias</strong>: opcao para avisar o cliente quando o atendimento for transferido de departamento.</li>
                <li><strong>Variaveis e templates</strong>: perfil base de mensagens e variaveis personalizadas.</li>
                <li><strong>E-mail (Brevo)</strong>: SMTP/API, remetente e teste de envio.</li>
                <li><strong>Teste de notificacoes</strong>: envia teste interno do portal para o usuario logado, testa popup nativo do navegador e testa a mensagem de transferencia via WhatsApp.</li>
            </ul>
        </section>

        <section id="templates" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Telas: Templates e variaveis</h2>
            <p style="color:#475569;line-height:1.75;">Os templates manuais apoiam respostas recorrentes. Ja as variaveis personalizadas funcionam tanto em mensagens automaticas quanto no chat manual, via atalhos como <code>/nome</code>, <code>/departamento</code> ou variaveis cadastradas pelo time.</p>
        </section>

        <section id="privacidade" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Solicitacoes LGPD e privacidade</h2>
            <p style="color:#475569;line-height:1.75;">Permite registrar solicitacoes de privacidade e, quando necessario, anonimizar contatos preservando o historico das conversas sem manter identificadores pessoais diretos.</p>
        </section>

        <section id="notificacoes" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Notificacoes</h2>
            <p style="color:#475569;line-height:1.75;">As notificacoes internas ficam no sino superior e tambem podem ser abertas na tela <strong>Notificacoes</strong>, onde o usuario acompanha os avisos e pode marcar tudo como lido.</p>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li><strong>Portal</strong>: novos atendimentos no departamento, transferencias, tickets e outros eventos internos.</li>
                <li><strong>Navegador</strong>: quando permitido pelo browser, o sistema tenta exibir popup nativo. Se o ambiente bloquear, usa toast interno como fallback.</li>
                <li><strong>Diagnostico</strong>: na tela da instancia existe uma verificacao do status das notificacoes nativas do navegador.</li>
            </ul>
        </section>

        <section id="perfil" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Tela: Meu perfil e acessos</h2>
            <p style="color:#475569;line-height:1.75;">A tela de perfil concentra dados pessoais, senha e preferencias basicas. Os acessos do sistema sao definidos pelo papel global do usuario e pelo vinculo dele com cada departamento.</p>
        </section>

        <section id="operacao" style="margin-bottom:26px;">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Rotina operacional recomendada</h2>
            <ol style="padding-left:18px;line-height:1.85;color:#475569;">
                <li>Validar empresa, departamentos, atendentes e instancia WhatsApp antes de iniciar a operacao.</li>
                <li>Acompanhar a fila principal na Central WhatsApp usando filtros de prioridade, sem responsavel e fora do horario.</li>
                <li>Assumir a conversa, responder, registrar anexos e manter o contato atualizado.</li>
                <li>Transferir para outro setor ou atendente quando o assunto sair do escopo atual.</li>
                <li>Usar solicitacao interna para demandas administrativas e ticket para problemas tecnicos.</li>
                <li>Em tickets, atualizar status, registrar observacoes e controlar baixa de estoque quando necessario.</li>
                <li>Encerrar a conversa somente quando a demanda estiver concluida ou formalmente pausada.</li>
            </ol>
        </section>

        <section id="boas-praticas">
            <h2 style="font-size:18px;font-weight:700;margin-bottom:8px;">Boas praticas</h2>
            <ul style="padding-left:18px;line-height:1.85;color:#475569;">
                <li>Use etiqueta ou patrimonio do equipamento no ticket, em vez de tentar cadastrar todo o parque de uma vez.</li>
                <li>Revise periodicamente as mensagens automaticas da instancia para evitar textos desatualizados.</li>
                <li>Mantenha telefones com DDI padronizado para melhorar roteamento e notificacoes.</li>
                <li>Evite usar o mesmo chamado para demandas diferentes; cada problema tecnico deve gerar um ticket proprio.</li>
                <li>Use as notificacoes do portal como apoio, mas nao substitua por completo o monitoramento da fila principal.</li>
                <li>Quando o cliente compartilhar um contato, aproveite o botao <strong>Criar contato</strong> para enriquecer a base sem redigitacao.</li>
            </ul>
        </section>
    </section>
</div>
@endsection
