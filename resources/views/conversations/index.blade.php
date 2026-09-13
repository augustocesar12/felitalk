@extends('layouts.painel')
@section('title', 'Central WhatsApp')
@section('body-class', 'conversation-index-workspace')

@push('head-scripts')
@vite('resources/js/app.js', 'realtime-build')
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
    const refreshUrl = new URL(@json(route('conversations.refresh')), window.location.origin);
    const currentParams = new URLSearchParams(window.location.search);
    const statsBlock = document.getElementById('conversationStats');
    const mineBlock = document.getElementById('myConversationsBlock');
    const listBlock = document.getElementById('conversationListBlock');
    const realtimeOrganizationChannel = @json('organizations.'.$realtimeOrganizationId.'.conversations');
    let lastInteractionAt = Date.now();

    currentParams.forEach((value, key) => refreshUrl.searchParams.set(key, value));

    function markConversationInteraction() {
        lastInteractionAt = Date.now();
    }

    ['input', 'change', 'focusin', 'keydown', 'submit'].forEach((eventName) => {
        document.addEventListener(eventName, markConversationInteraction, true);
    });

    function shouldPauseRefresh() {
        const activeTag = document.activeElement?.tagName?.toLowerCase();

        if (['input', 'textarea', 'select'].includes(activeTag || '')) {
            return true;
        }

        return Date.now() - lastInteractionAt < 10000;
    }

    async function refreshConversationIndex() {
        if (document.hidden || shouldPauseRefresh()) return;

        try {
            const response = await fetch(refreshUrl.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) return;

            const data = await response.json();

            if (statsBlock && data.stats_html) statsBlock.innerHTML = data.stats_html;
            if (mineBlock && data.mine_html) mineBlock.innerHTML = data.mine_html;
            if (listBlock && data.list_html) {
                listBlock.innerHTML = data.list_html;
                window.initializeErproDatatables?.(listBlock);
            }
        } catch (error) {
            console.debug('Nao foi possivel atualizar a lista de atendimentos agora.', error);
        }
    }

    let conversationFallbackTimer = null;

    function startConversationFallback() {
        if (conversationFallbackTimer) return;
        conversationFallbackTimer = window.setInterval(refreshConversationIndex, 60000);
    }

    function stopConversationFallback() {
        if (!conversationFallbackTimer) return;
        window.clearInterval(conversationFallbackTimer);
        conversationFallbackTimer = null;
    }

    let conversationIndexRealtimeInitialized = false;

    function initializeConversationIndexRealtime() {
        if (conversationIndexRealtimeInitialized || !window.Echo || !realtimeOrganizationChannel) return;
        conversationIndexRealtimeInitialized = true;

        window.Echo.private(realtimeOrganizationChannel)
            .listen('.conversation.changed', () => refreshConversationIndex());

        const websocket = window.Echo.connector?.pusher?.connection;
        websocket?.bind('connected', () => {
            stopConversationFallback();
            refreshConversationIndex();
        });
        websocket?.bind('disconnected', startConversationFallback);
        websocket?.bind('unavailable', startConversationFallback);
    }

    startConversationFallback();
    initializeConversationIndexRealtime();
    window.addEventListener('felitalk:realtime-ready', initializeConversationIndexRealtime, { once: true });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshConversationIndex();
    });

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
