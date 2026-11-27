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

        @if($conversation->customerCompany)
            <section class="atende-context-section" aria-label="Empresa cliente">
                <div class="atende-section-title">
                    <strong>Empresa</strong>
                    <a href="{{ route('customer-companies.show', $conversation->customerCompany) }}">Visão 360</a>
                </div>
                <div class="atende-summary-box">
                    <strong>{{ $conversation->customerCompany->displayName() }}</strong>
                    <span>{{ $conversation->customerCompany->legal_name }}</span>
                    @if($conversation->customerCompany->tax_id)<span>{{ mb_strtoupper($conversation->customerCompany->tax_id_type ?: 'Documento') }}: {{ $conversation->customerCompany->tax_id }}</span>@endif
                    @if($conversationCompanyContact)<span>{{ $conversation->contact?->name }} — {{ $conversationCompanyContact->pivot->role ?: ($conversationCompanyContact->pivot->position ?: 'Contato') }}</span>@endif
                    <span>Departamento: {{ $conversation->customerCompany->department?->name ?? 'Não definido' }}</span>
                    <span>Responsável: {{ $conversation->customerCompany->responsibleUser?->name ?? 'Não definido' }}</span>
                </div>
                @if($canChangeCompanyContext)
                    <details class="ft-more-actions" style="margin-top:8px;">
                        <summary>Alterar contexto</summary>
                        <form method="POST" action="{{ route('conversations.customer-company.update', $conversation) }}">
                            @csrf @method('PATCH')
                            <select name="customer_company_id" class="form-control-erpro">
                                <option value="">Remover contexto</option>
                                @foreach($conversationCompanyOptions as $company)<option value="{{ $company->id }}" @selected($company->id === $conversation->customer_company_id)>{{ $company->displayName() }}{{ $company->tax_id ? ' · '.$company->tax_id : '' }}</option>@endforeach
                            </select>
                            <button type="submit" class="btn-outline-erpro" style="margin-top:8px;">Salvar contexto</button>
                        </form>
                    </details>
                @endif
                @include('conversations.partials.company-link-form')
            </section>
        @elseif($conversation->contact && $conversationCompanyOptions->isNotEmpty())
            <section class="atende-context-section" aria-label="Identificar empresa cliente">
                <div class="atende-section-title"><strong>Empresa</strong></div>
                <div class="atende-summary-box is-empty">
                    <strong>Contexto não identificado</strong>
                    <span>{{ $conversation->contact->name }} está vinculado a {{ $conversationCompanyOptions->count() }} {{ $conversationCompanyOptions->count() === 1 ? 'empresa' : 'empresas' }}.</span>
                </div>
                @if($canChangeCompanyContext)
                    <form method="POST" action="{{ route('conversations.customer-company.update', $conversation) }}" style="margin-top:8px;">
                        @csrf @method('PATCH')
                        <select name="customer_company_id" class="form-control-erpro" required>
                            <option value="">Identificar empresa</option>
                            @foreach($conversationCompanyOptions as $company)<option value="{{ $company->id }}">{{ $company->displayName() }}{{ $company->tax_id ? ' · '.$company->tax_id : '' }}</option>@endforeach
                        </select>
                        <button type="submit" class="btn-primary-erpro" style="margin-top:8px;">Confirmar empresa</button>
                    </form>
                @endif
                @include('conversations.partials.company-link-form')
            </section>
        @elseif($conversation->contact)
            <section class="atende-context-section" aria-label="Vincular empresa cliente">
                <div class="atende-section-title"><strong>Empresa</strong></div>
                <div class="atende-summary-box is-empty">
                    <strong>Contato sem empresa vinculada</strong>
                    <span>Vincule uma empresa existente ou cadastre uma nova sem sair do contexto deste atendimento.</span>
                </div>
                @include('conversations.partials.company-link-form')
            </section>
        @endif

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

        @if($schedulingEnabled ?? false)
            <section class="atende-context-section" aria-label="Agenda do cliente">
                <div class="atende-section-title"><strong>Agenda</strong></div>
                <div class="atende-summary-box" id="schedulingContextCard" aria-live="polite" data-scheduling-edit-next role="button" tabindex="0" aria-label="Editar próximo agendamento">
                    <strong>Próximo agendamento</strong>
                    <span id="schedulingCardStatus">Carregando agenda...</span>
                    <span id="schedulingCardDetails"></span>
                </div>
                <div class="atende-action-grid" style="margin-top:8px;">
                    <button type="button" class="primary" data-bs-toggle="offcanvas" data-bs-target="#schedulingDrawer">Agendar</button>
                    <button type="button" data-scheduling-open-erpro>Abrir agenda completa ↗</button>
                </div>
            </section>
        @endif

        @if(config('features.ui.ai_copilot') && auth()->user()->hasFeature('ai'))
            <section class="atende-context-section">
                <div class="atende-section-title"><strong>Copiloto IA</strong><span class="atende-pro-label">Assistivo</span></div>
                <div class="atende-summary-box" id="aiCopilotResult">
                    <strong>Motivo atual</strong>
                    <span id="aiSummaryText">{{ $conversation->ai_summary ?: ($conversation->last_message ?: 'Gere uma análise quando precisar.') }}</span>
                </div>
                <div class="atende-action-grid" style="margin-top:8px;">
                    <button type="button" data-ai-feature="summary">Resumo</button>
                    <button type="button" data-ai-feature="intent">Intenção</button>
                    <button type="button" data-ai-feature="topic">Tópico</button>
                    <button type="button" data-ai-feature="reply">Sugerir resposta</button>
                    <button type="button" data-ai-feature="opportunity">Oportunidade</button>
                </div>
                <small id="aiCopilotStatus" role="status" aria-live="polite"></small>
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
            @php
                $servicesAutomation = app(\App\Services\Scheduling\ServicesAutomationPolicy::class);
                $servicesAutomationEngine = $servicesAutomation->engine($conversation);
                $servicesContextKey = $servicesAutomationEngine === \App\Services\Scheduling\ServicesAutomationPolicy::ENGINE_V2
                    ? 'services_context'
                    : 'guided_scheduling';
                $servicesContext = (array) data_get($conversation->metadata, $servicesContextKey, []);
                $servicesContextVersion = (int) ($servicesContext['version'] ?? 0);
                $servicesCanContinue = ($servicesContext['stage'] ?? 'idle') !== 'idle'
                    && ! ($servicesContext['handoff'] ?? false);
                $servicesAutomationPaused = $conversation->status !== 'closed'
                    && ($conversation->requires_human || $conversation->assigned_user_id || ! $conversation->bot_enabled);
                $servicesAutomationAvailable = $servicesAutomation->enabledForConversation($conversation);
            @endphp
            <div class="atende-action-grid">
                @if($canAssign)
                    <form method="POST" action="{{ route('conversations.assign', $conversation) }}" data-swal-confirm="true" data-swal-icon="question" data-swal-title="Assumir atendimento?" data-swal-text="Voce passara a ser o atendente responsavel por esta conversa." data-swal-confirm-button="Sim, assumir">
                        @csrf
                        <button type="submit" class="primary">Assumir</button>
                    </form>
                @endif
                @if($canReply && $servicesAutomationPaused && $servicesAutomationAvailable)
                    @if($servicesCanContinue)
                        <form method="POST" action="{{ route('conversations.automation.resume', $conversation) }}" data-swal-confirm="true" data-swal-icon="question" data-swal-title="Continuar atendimento guiado?" data-swal-text="A conversa voltara para a automacao preservando o contexto ainda valido." data-swal-confirm-button="Sim, continuar">
                            @csrf
                            <input type="hidden" name="expected_version" value="{{ $servicesContextVersion }}">
                            <input type="hidden" name="mode" value="continue">
                            <button type="submit">Continuar automacao</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('conversations.automation.resume', $conversation) }}" data-swal-confirm="true" data-swal-icon="warning" data-swal-title="Reiniciar atendimento guiado?" data-swal-text="O contexto atual sera invalidado e a automacao recomecara pelo inicio." data-swal-confirm-button="Sim, reiniciar">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $servicesContextVersion }}">
                        <input type="hidden" name="mode" value="restart">
                        <button type="submit">Reiniciar automacao</button>
                    </form>
                @endif
                <button type="button" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="user" @disabled(! $canTransfer)>Transferir</button>
                <button type="button" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="department" @disabled(! $canTransfer)>Encaminhar</button>
                    <form data-conversation-action="reopen" @if(! $canReopen) hidden @endif method="POST" action="{{ route('conversations.reopen', $conversation) }}" data-swal-confirm="true" data-swal-icon="question" data-swal-title="Reabrir atendimento?" data-swal-text="A conversa voltara para a fila ativa e podera receber novas mensagens." data-swal-confirm-button="Sim, reabrir">
                        @csrf
                        <button type="submit" @disabled(! $canReopen)>Reabrir</button>
                    </form>
                @if($canReopen && $servicesAutomationAvailable)
                    <form method="POST" action="{{ route('conversations.automation.reopen', $conversation) }}" data-swal-confirm="true" data-swal-icon="question" data-swal-title="Reabrir com automacao?" data-swal-text="O atendimento sera reaberto sem responsavel humano e o fluxo guiado recomecara." data-swal-confirm-button="Sim, reabrir">
                        @csrf
                        <input type="hidden" name="mode" value="automatic">
                        <input type="hidden" name="expected_version" value="{{ $servicesContextVersion }}">
                        <button type="submit">Reabrir com automacao</button>
                    </form>
                @endif
                <details class="ft-more-actions" data-conversation-more-actions data-can-delete="{{ $canDelete ? 'true' : 'false' }}" @if(! $canClose && ! $canDelete) hidden @endif>
                    <summary>Mais ações</summary>
                    <div>
                    <form data-conversation-action="close" @if(! $canClose) hidden @endif method="POST" action="{{ route('conversations.close', $conversation) }}" data-swal-confirm="true" data-swal-icon="warning" data-swal-title="Encerrar atendimento?" data-swal-text="O atendimento sera encerrado e o cliente precisara enviar nova mensagem para reabrir o fluxo." data-swal-confirm-button="Sim, encerrar" data-swal-confirm-color="#dc2626">
                        @csrf
                        <button type="submit" class="danger" @disabled(! $canClose)>Encerrar</button>
                    </form>
                @if($canDelete)
                    <form method="POST" action="{{ route('conversations.destroy', $conversation) }}" data-swal-confirm="true" data-swal-icon="warning" data-swal-title="Excluir atendimento?" data-swal-text="O atendimento sairá da central. Mensagens e anexos serão preservados para auditoria." data-swal-confirm-button="Sim, excluir" data-swal-confirm-color="#dc2626">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="danger">Excluir</button>
                    </form>
                @endif
                    </div>
                </details>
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
                        <label for="newOpportunityTitle">Título da oportunidade</label>
                        <input id="newOpportunityTitle" type="text" name="title" class="form-control-erpro" maxlength="255" required placeholder="Título da oportunidade">
                        <label for="newOpportunityStage">Etapa</label>
                        <select id="newOpportunityStage" name="stage_id" class="form-control-erpro mt-2" required>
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

@if(config('features.ui.ai_copilot') && auth()->user()->hasFeature('ai'))
@push('scripts')
<script>
(() => {
    const status = document.getElementById('aiCopilotStatus');
    const endpoint = @json(route('conversations.ai', [$conversation, '__feature__']));
    const labels = {intent: 'Intenção', topic: 'Tópico', opportunity: 'Oportunidade'};
    document.querySelectorAll('[data-ai-feature]').forEach(button => button.addEventListener('click', async () => {
        const feature = button.dataset.aiFeature;
        button.disabled = true;
        status.textContent = 'Analisando somente o contexto necessário...';
        try {
            const response = await fetch(endpoint.replace('__feature__', feature), {
                method: 'POST', credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Não foi possível concluir a análise.');
            const result = data.result || {};
            if (feature === 'summary') document.getElementById('aiSummaryText').textContent = result.summary;
            if (feature === 'reply') {
                const composer = document.getElementById('replyBody');
                if (composer) composer.value = result.reply;
                status.textContent = 'Sugestão inserida para você revisar, editar ou descartar. Nada foi enviado.';
                return;
            }
            if (feature === 'opportunity') {
                status.textContent = result.likely ? `Possível oportunidade: ${result.title}. Confirme antes de criar.` : 'A análise não identificou uma oportunidade clara.';
                return;
            }
            if (feature !== 'summary') status.textContent = `${labels[feature]} sugerido: ${result[feature]} (${Math.round((result.confidence || 0) * 100)}%).`;
            else status.textContent = 'Resumo atualizado. Revise antes de usá-lo em uma decisão.';
        } catch (error) {
            status.textContent = error.message + ' O atendimento continua normalmente.';
        } finally {
            button.disabled = false;
        }
    }));
})();
</script>
@endpush
@endif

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
