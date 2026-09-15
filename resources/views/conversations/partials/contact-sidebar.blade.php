<aside class="atende-context" id="contactDetailsCard" aria-label="Contexto do atendimento">
    <header class="atende-context-header">
        <strong>Contexto do atendimento</strong>
        <button type="button" id="mobileContextClose" class="atende-icon-button atende-mobile-only" aria-label="Fechar contexto"><i class="bi bi-x-lg"></i></button>
    </header>

    <div class="atende-context-scroll">
        <section class="atende-profile">
            @if($conversation->contact?->photoUrl())
                <button type="button" class="atende-profile-photo" data-bs-toggle="modal" data-bs-target="#contactPhotoModal" aria-label="Ampliar foto do contato">
                    <img src="{{ $conversation->contact->photoUrl() }}" alt="Foto de {{ $conversation->contact?->name }}">
                </button>
            @else
                <span class="atende-avatar tone-2 large">{{ $contactInitials ?: 'C' }}</span>
            @endif
            <strong>{{ $conversation->contact?->name ?? 'Contato sem nome' }}</strong>
            <span>{{ $conversation->contact?->phone ?? '-' }}</span>
        </section>

        <section class="atende-context-section">
            <div class="atende-section-title">
                <strong>Dados do contato</strong>
                @if($canEditContact)<button type="button" data-bs-toggle="modal" data-bs-target="#contactEditModal">Editar</button>@endif
            </div>
            <dl class="atende-details">
                <div><dt>Tipo</dt><dd>{{ $contactTypeOptions[$conversation->contact?->contact_type ?? 'unknown'] ?? 'Nao definido' }}</dd></div>
                @if(app(\App\Services\Features\FeatureManager::class)->enabled($conversation->organization, 'school'))
                <div><dt>Aluno</dt><dd>{{ $conversation->contact?->students->pluck('name')->implode(', ') ?: ($conversation->contact?->student_name ?: '-') }}</dd></div>
                <div><dt>Turma</dt><dd>{{ $conversation->contact?->classrooms->pluck('name')->implode(', ') ?: '-' }}</dd></div>
                @endif
                <div><dt>E-mail</dt><dd>{{ $conversation->contact?->email ?? '-' }}</dd></div>
            </dl>
        </section>

        <section class="atende-context-section">
            <div class="atende-section-title"><strong>Organizacao</strong></div>
            <div class="atende-tags">
                <span>{{ $conversation->currentDepartment?->name ?? 'Triagem' }}</span>
                @if($conversation->contact?->contact_type)<span>{{ $contactTypeOptions[$conversation->contact->contact_type] ?? $conversation->contact->contact_type }}</span>@endif
                @foreach($conversation->contact?->tags ?? [] as $tag)<span class="amber">{{ $tag->name }}</span>@endforeach
            </div>
        </section>

        @if(auth()->user()->hasFeature('ai_summary'))
            <section class="atende-context-section">
                <div class="atende-section-title"><strong>Resumo por IA</strong><span class="atende-pro-label">Pro</span></div>
                <div class="atende-summary-box">
                    <strong>Motivo atual</strong>
                    <span>{{ $conversation->ai_summary ?: ($conversation->last_message ?: 'O resumo sera gerado conforme o atendimento evoluir.') }}</span>
                </div>
            </section>
        @endif

        <section class="atende-context-section">
            <div class="atende-section-title">
                <strong>Oportunidade</strong>
                <a href="{{ route('crm.index', ['search' => $conversation->contact?->name]) }}">Abrir no CRM</a>
            </div>
            @forelse($crmOpportunities as $opportunity)
                <div class="atende-summary-box">
                    <strong>{{ $opportunity->title }} · {{ \App\Support\BrazilianMoney::format($opportunity->value) }}</strong>
                    <span>Etapa: {{ \App\Models\CrmOpportunity::stageLabel($opportunity->stage) }}</span>
                    @if($opportunity->next_action)<span>Proxima acao: {{ $opportunity->next_action }}</span>@endif
                </div>
            @empty
                <div class="atende-summary-box is-empty"><span>Nenhuma oportunidade vinculada.</span><a href="{{ route('crm.index', ['search' => $conversation->contact?->name]) }}">Criar oportunidade</a></div>
            @endforelse
        </section>

        <section class="atende-context-section">
            <div class="atende-section-title"><strong>Acoes</strong></div>
            <div class="atende-action-grid">
                @if($canAssign)
                    <form method="POST" action="{{ route('conversations.assign', $conversation) }}" data-swal-confirm="true" data-swal-icon="question" data-swal-title="Assumir atendimento?" data-swal-text="Voce passara a ser o atendente responsavel por esta conversa." data-swal-confirm-button="Sim, assumir">
                        @csrf
                        <button type="submit" class="primary">Assumir</button>
                    </form>
                @endif
                <button type="button" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="user" @disabled(! $canTransfer)>Transferir</button>
                <button type="button" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="department" @disabled(! $canTransfer)>Encaminhar</button>
                @if($conversation->status === 'closed')
                    <form method="POST" action="{{ route('conversations.reopen', $conversation) }}" data-swal-confirm="true" data-swal-icon="question" data-swal-title="Reabrir atendimento?" data-swal-text="A conversa voltara para a fila ativa e podera receber novas mensagens." data-swal-confirm-button="Sim, reabrir">
                        @csrf
                        <button type="submit">Reabrir</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('conversations.close', $conversation) }}" data-swal-confirm="true" data-swal-icon="warning" data-swal-title="Encerrar atendimento?" data-swal-text="O atendimento sera encerrado e o cliente precisara enviar nova mensagem para reabrir o fluxo." data-swal-confirm-button="Sim, encerrar" data-swal-confirm-color="#dc2626">
                        @csrf
                        <button type="submit" class="danger" @disabled(! $canClose)>Encerrar</button>
                    </form>
                @endif
                @if($canDelete)
                    <form method="POST" action="{{ route('conversations.destroy', $conversation) }}" data-swal-confirm="true" data-swal-icon="warning" data-swal-title="Excluir atendimento?" data-swal-text="O atendimento sairá da central. Mensagens e anexos serão preservados para auditoria." data-swal-confirm-button="Sim, excluir" data-swal-confirm-color="#dc2626">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="danger">Excluir</button>
                    </form>
                @endif
            </div>
        </section>

        <section class="atende-context-section atende-operational-details">
            <span class="visually-hidden">Operacional</span>
            <div class="atende-section-title"><strong>Detalhes operacionais</strong></div>
            <dl class="atende-details">
                <div><dt>Status</dt><dd data-sync-status>{{ \App\Models\Conversation::statusLabel($conversation->status) }}</dd></div>
                <div><dt>Primeira resposta (SLA)</dt><dd data-sync-sla="first_response_due_at">{{ $conversation->first_response_due_at?->format('d/m/Y H:i') ?? 'Não definido' }}</dd></div>
                <div><dt>Resolução (SLA)</dt><dd data-sync-sla="resolution_due_at">{{ $conversation->resolution_due_at?->format('d/m/Y H:i') ?? 'Não definido' }}</dd></div>
                <div><dt>Horario</dt><dd>{{ $isDepartmentOpen ? 'Dentro do horario' : 'Fora do horario' }}</dd></div>
                <div><dt>Abertura</dt><dd>{{ $conversation->created_at?->format('d/m/Y H:i') }}</dd></div>
            </dl>
        </section>

        @if($internalReferenceCode)
            <section class="atende-context-section">
                <div class="atende-section-title"><strong>Referencia interna</strong></div>
                <div class="atende-summary-box"><strong>{{ $internalReferenceCode }}</strong></div>
            </section>
        @endif

        @if($conversationOpportunities->isNotEmpty() || $opportunityPipelines->isNotEmpty())
            <section class="atende-context-section" aria-label="Oportunidades da conversa">
                <div class="atende-section-title"><strong>Oportunidades</strong></div>
                @foreach($conversationOpportunities as $opportunity)
                    <div class="atende-summary-box">
                        <strong>{{ $opportunity->title }}</strong>
                        <span>{{ $opportunity->stage?->name }} · {{ $opportunity->owner?->name ?? 'Sem responsável' }}</span>
                    </div>
                @endforeach
                @if($canEditContact && $opportunityPipelines->flatMap->stages->isNotEmpty())
                    <form method="POST" action="{{ route('opportunities.from-conversation', $conversation) }}" class="mt-2">
                        @csrf
                        <input type="text" name="title" class="form-control-erpro" maxlength="255" required placeholder="Título da oportunidade">
                        <select name="stage_id" class="form-control-erpro mt-2" required>
                            @foreach($opportunityPipelines as $pipeline)
                                @foreach($pipeline->stages as $stage)<option value="{{ $stage->id }}">{{ $pipeline->name }} · {{ $stage->name }}</option>@endforeach
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm btn-primary mt-2">Criar oportunidade</button>
                    </form>
                @endif
            </section>
        @endif

        @if($eventTimeline->isNotEmpty())
            <section class="atende-context-section" aria-label="Linha do tempo do atendimento">
                <div class="atende-section-title"><strong>Linha do tempo</strong></div>
                @foreach($eventTimeline as $event)
                    <div class="atende-summary-box">
                        <strong>{{ $event['title'] }}</strong>
                        @if($event['description'])<span>{{ $event['description'] }}</span>@endif
                        @if($event['department_context'])<span>{{ $event['department_context'] }}</span>@endif
                        @if($event['user_context'])<span>{{ $event['user_context'] }}</span>@endif
                        <span>{{ $event['created_at']?->format('d/m/Y H:i') }}</span>
                    </div>
                @endforeach
            </section>
        @endif
    </div>
</aside>

@if($conversation->contact?->photoUrl())
    <div class="modal fade" id="contactPhotoModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content atende-photo-modal">
                <div class="modal-header"><h5 class="modal-title">{{ $conversation->contact?->name ?? 'Contato' }}</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
                <div class="modal-body"><img src="{{ $conversation->contact->photoUrl() }}" alt="Foto de {{ $conversation->contact?->name }}"></div>
            </div>
        </div>
    </div>
@endif
