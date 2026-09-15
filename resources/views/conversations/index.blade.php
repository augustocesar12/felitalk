@extends('layouts.painel')
@section('title', 'Central WhatsApp')
@section('body-class', 'conversation-index-workspace')

@push('head-scripts')
@vite('resources/js/app.js')
@endpush

@section('content')
@php
    $workspaceStats = [
        'all' => $conversations->total(),
        'unread' => $stats['unread'],
        'mine' => $stats['mine'],
        'waiting' => $stats['waiting'],
    ];
@endphp
<div class="atende-workspace is-empty">
    <span class="visually-hidden">Central de Atendimento · Meus atendimentos · Interno portal · Sem responsavel</span>
    @include('conversations.partials.workspace-list', ['activeConversationId' => null])

    <section class="atende-chat atende-chat-empty">
        @if(!$whatsappConnected)
            <div style="width:min(520px,calc(100% - 40px));background:#fff;border:1px solid #dce5e8;border-radius:18px;padding:28px;box-shadow:0 14px 40px rgba(15,59,54,.08);text-align:left;">
                <div style="width:52px;height:52px;border-radius:16px;background:#dff6f0;color:#087f6d;display:grid;place-items:center;font-size:24px;margin-bottom:18px;"><i class="bi bi-whatsapp"></i></div>
                <div style="font-size:12px;font-weight:800;letter-spacing:.08em;color:#087f6d;text-transform:uppercase;margin-bottom:7px;">Primeiro passo</div>
                <h2 style="margin:0 0 8px;">Conecte o WhatsApp da empresa</h2>
                <p style="margin:0 0 20px;max-width:440px;">Autorize sua empresa diretamente no ambiente seguro da Meta. Nenhuma senha, chave ou token será solicitado pelo FeliTalk.</p>
                @if($canManageWhatsappOnboarding)
                    <div style="display:flex;gap:9px;flex-wrap:wrap;">
                        <a href="{{ route('settings.whatsapp-instances.index') }}" class="atende-primary-action" style="text-decoration:none;">
                            <i class="bi bi-facebook"></i> Conectar com a Meta
                        </a>
                        <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal">
                            <i class="bi bi-qr-code"></i> Conectar por QR
                        </button>
                    </div>
                @else
                    <div style="font-size:13px;color:#64748b;background:#f3f6f8;border-radius:10px;padding:12px 14px;">Solicite ao administrador da empresa que conclua esta conexao.</div>
                @endif
            </div>
        @else
            <div class="atende-empty-chat-mark"><i class="bi bi-chat-heart"></i></div>
            <h2>Central de atendimento</h2>
            <p>Selecione uma conversa para atender, consultar o historico e acessar o contexto do contato.</p>
            @if($canStartConversation)
                <button type="button" class="atende-primary-action" data-bs-toggle="modal" data-bs-target="#startConversationModal">
                    <i class="bi bi-plus-lg"></i> Novo atendimento
                </button>
            @endif
        @endif
    </section>

    <aside class="atende-context atende-context-empty">
        <header><strong>Contexto do atendimento</strong></header>
        <div><i class="bi bi-person-vcard"></i><span>Os dados do contato aparecerao aqui.</span></div>
    </aside>
</div>

@if(!$whatsappConnected && $canManageWhatsappOnboarding)
    @include('settings.whatsapp-instances.partials.qr-onboarding')
@endif

@if($canStartConversation)
    <div class="modal fade" id="startConversationModal" tabindex="-1" aria-labelledby="startConversationModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="startConversationModalLabel">Nova conversa</h5>
                        <div style="font-size:12px;color:#6b7280;">Inicie um atendimento com um contato cadastrado ou um novo numero de WhatsApp.</div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <form method="POST" action="{{ route('conversations.start') }}">
                    @csrf
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label-erpro">Instancia WhatsApp</label>
                                <select name="whatsapp_instance_id" class="form-control-erpro" required>
                                    <option value="">Selecione</option>
                                    @foreach($activeWhatsappInstances as $instance)
                                        <option value="{{ $instance->id }}" @selected(old('whatsapp_instance_id') == $instance->id)>{{ $instance->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Departamento inicial</label>
                                <select name="department_id" class="form-control-erpro" required>
                                    <option value="">Selecione</option>
                                    @foreach($startConversationDepartments as $department)
                                        <option value="{{ $department->id }}" @selected(old('department_id') == $department->id)>{{ $department->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Contato ja cadastrado</label>
                                <select name="contact_id" id="startConversationContactId" class="form-control-erpro" data-placeholder="Buscar contato por nome ou telefone">
                                    <option value="">Cadastrar rapido por nome e telefone</option>
                                    @foreach($startConversationContacts as $contact)
                                        @php
                                            $linkedStudentNames = $contact->students
                                                ->pluck('name')
                                                ->push($contact->student_name)
                                                ->filter()
                                                ->unique()
                                                ->implode(', ');
                                        @endphp
                                        <option value="{{ $contact->id }}" @selected(old('contact_id') == $contact->id)>{{ $contact->name }} - {{ $contact->phone }}@if($linkedStudentNames) - Aluno(s): {{ $linkedStudentNames }}@endif</option>
                                    @endforeach
                                </select>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Se selecionar um contato cadastrado, os campos abaixo ficam opcionais.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Nome do contato</label>
                                <input type="text" name="contact_name" id="startConversationContactName" class="form-control-erpro" value="{{ old('contact_name') }}" placeholder="Ex.: Maria Silva">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">WhatsApp do contato</label>
                                <input type="text" name="contact_phone" id="startConversationContactPhone" class="form-control-erpro" value="{{ old('contact_phone') }}" placeholder="Ex.: 11999999999, 5511999999999 ou +5511999999999">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Se informar sem DDI, o sistema completa com 55 ao iniciar a conversa.</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Primeira mensagem</label>
                                <textarea name="body" class="form-control-erpro" rows="4" placeholder="Digite a primeira mensagem para o cliente..." required>{{ old('body') }}</textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn-primary-erpro">
                            <i class="bi bi-send"></i> Iniciar conversa
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script>
    const syncUrl = new URL(@json(route('conversations.sync')), window.location.origin);
    const currentParams = new URLSearchParams(window.location.search);
    const conversationList = document.querySelector('.atende-conversation-list');
    const realtimeStatus = document.getElementById('realtimeStatus');
    const realtimeOrganizationChannel = @json('organizations.'.$realtimeOrganizationId.'.conversations');
    let realtimeCursor = Number(@json($realtimeCursor));
    let globalUnreadTotal = Number(@json($stats['unread']));
    let syncInFlight = false;
    let syncQueued = false;
    let websocketHealthy = false;
    let reconciliationTimer = null;
    const telemetryUrl = @json(route('realtime.telemetry'));
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

    currentParams.forEach((value, key) => syncUrl.searchParams.set(key, value));

    function setRealtimeState(state) {
        if (!realtimeStatus) return;
        realtimeStatus.dataset.state = state;
        realtimeStatus.textContent = state === 'connected'
            ? 'Atualização em tempo real'
            : (state === 'syncing' ? 'Sincronizando…' : 'Conexão instável. Sincronizando.');
    }

    function updateDocumentUnread() {
        const cleanTitle = document.title.replace(/^\(\d+\)\s+/, '');
        document.title = globalUnreadTotal > 0 ? `(${globalUnreadTotal}) ${cleanTitle}` : cleanTitle;
    }

    function placeConversation(item) {
        if (!conversationList || !item?.html) return;
        const template = document.createElement('template');
        template.innerHTML = item.html.trim();
        const replacement = template.content.firstElementChild;
        if (!replacement) return;

        const current = conversationList.querySelector(`[data-conversation-id="${item.id}"]`);
        const previousUnread = Number(current?.dataset.unreadCount || 0);
        globalUnreadTotal = Math.max(0, globalUnreadTotal - previousUnread + Number(item.unread_count || 0));
        current?.remove();
        conversationList.querySelector('.atende-empty-list')?.remove();

        const replacementSort = Number(replacement.dataset.sortKey || 0);
        const before = Array.from(conversationList.querySelectorAll('[data-conversation-id]'))
            .find((element) => Number(element.dataset.sortKey || 0) < replacementSort);
        conversationList.insertBefore(replacement, before || null);
        replacement.classList.add('is-realtime-updated');
        replacement.addEventListener('animationend', () => replacement.classList.remove('is-realtime-updated'), { once: true });
        updateDocumentUnread();
    }

    function removeConversation(conversationId) {
        const current = conversationList?.querySelector(`[data-conversation-id="${conversationId}"]`);
        if (!current) return;
        globalUnreadTotal = Math.max(0, globalUnreadTotal - Number(current.dataset.unreadCount || 0));
        current.remove();
        updateDocumentUnread();
    }

    async function reportRealtime(event, clientReceivedAt, transport) {
        if (!event || !csrfToken) return;
        fetch(telemetryUrl, {
            method: 'POST',
            keepalive: true,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify({
                conversation_id: event.conversation_id,
                message_id: event.message_id,
                cursor: event.cursor,
                correlation_id: event.correlation_id,
                broadcast_dispatched_at: event.broadcast_dispatched_at,
                client_received_at: clientReceivedAt,
                ui_rendered_at: new Date().toISOString(),
                transport,
            }),
        }).catch(() => {});
    }

    async function reconcileConversations(realtimeEvent = null) {
        if (document.hidden) return;
        if (syncInFlight) {
            syncQueued = true;
            return;
        }
        syncInFlight = true;
        const clientReceivedAt = new Date().toISOString();
        let hasMore = false;
        setRealtimeState(websocketHealthy ? 'connected' : 'syncing');

        try {
            const url = new URL(syncUrl);
            url.searchParams.set('cursor', realtimeCursor);
            const knownIds = Array.from(conversationList?.querySelectorAll('[data-conversation-id]') || [])
                .map((element) => element.dataset.conversationId)
                .filter(Boolean)
                .slice(0, 50);
            if (knownIds.length) url.searchParams.set('known_ids', knownIds.join(','));
            const response = await fetch(url.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) throw new Error(`sync:${response.status}`);

            const data = await response.json();
            data.removed?.forEach(removeConversation);
            data.conversations?.forEach(placeConversation);
            globalUnreadTotal = Number(data.unread_total ?? globalUnreadTotal);
            const unreadBadge = document.querySelector('[data-filter-count="unread"] span');
            if (unreadBadge) unreadBadge.textContent = globalUnreadTotal;
            updateDocumentUnread();
            realtimeCursor = Math.max(realtimeCursor, Number(data.cursor || 0));
            setRealtimeState(websocketHealthy ? 'connected' : 'degraded');
            hasMore = Boolean(data.has_more);
            await reportRealtime(realtimeEvent, clientReceivedAt, realtimeEvent ? 'websocket' : 'reconciliation');
        } catch (error) {
            setRealtimeState('degraded');
            console.debug('Nao foi possivel sincronizar os atendimentos agora.', error);
        } finally {
            syncInFlight = false;
            if (hasMore || syncQueued) {
                syncQueued = false;
                window.setTimeout(() => reconcileConversations(), 0);
            }
        }
    }

    function scheduleReconciliation() {
        if (reconciliationTimer) window.clearInterval(reconciliationTimer);
        reconciliationTimer = window.setInterval(reconcileConversations, websocketHealthy ? 10000 : 3000);
    }

    let conversationIndexRealtimeInitialized = false;

    function initializeConversationIndexRealtime() {
        if (conversationIndexRealtimeInitialized || !window.Echo || !realtimeOrganizationChannel) return;
        conversationIndexRealtimeInitialized = true;

        window.Echo.private(realtimeOrganizationChannel)
            .listen('.conversation.changed', (event) => reconcileConversations(event));

        const websocket = window.Echo.connector?.pusher?.connection;
        const handleConnected = () => {
            websocketHealthy = true;
            setRealtimeState('connected');
            scheduleReconciliation();
            reconcileConversations();
        };
        websocket?.bind('connected', handleConnected);
        ['disconnected', 'unavailable', 'failed'].forEach((event) => websocket?.bind(event, () => {
            websocketHealthy = false;
            setRealtimeState('degraded');
            scheduleReconciliation();
            reconcileConversations();
        }));

        if (websocket?.state === 'connected') {
            handleConnected();
        }
    }

    scheduleReconciliation();
    updateDocumentUnread();
    initializeConversationIndexRealtime();
    window.addEventListener('felitalk:realtime-ready', initializeConversationIndexRealtime, { once: true });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) reconcileConversations();
    });
    window.addEventListener('online', reconcileConversations);

    const startConversationContactId = document.getElementById('startConversationContactId');
    const startConversationContactName = document.getElementById('startConversationContactName');
    const startConversationContactPhone = document.getElementById('startConversationContactPhone');

    function toggleStartConversationManualFields() {
        const hasExistingContact = !! startConversationContactId?.value;

        if (startConversationContactName) {
            startConversationContactName.disabled = hasExistingContact;
        }

        if (startConversationContactPhone) {
            startConversationContactPhone.disabled = hasExistingContact;
        }
    }

    startConversationContactId?.addEventListener('change', toggleStartConversationManualFields);
    toggleStartConversationManualFields();

    @if($errors->any() && old('body'))
        const startConversationModalElement = document.getElementById('startConversationModal');
        if (startConversationModalElement && window.bootstrap) {
            window.addEventListener('load', function () {
                bootstrap.Modal.getOrCreateInstance(startConversationModalElement).show();
            });
        }
    @endif
</script>
@endpush
