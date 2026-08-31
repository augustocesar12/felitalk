@extends('layouts.painel')
@section('title', 'Central WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>Central de Atendimento</h1>
        <p>Atendimentos recebidos pelo WhatsApp, organizados por departamento.</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        @auth
            @if(! auth()->user()->isViewer())
                @if($canStartConversation)
                    <button type="button" class="btn-primary-erpro" data-bs-toggle="modal" data-bs-target="#startConversationModal">
                        <i class="bi bi-chat-dots"></i> Nova conversa
                    </button>
                @endif
                <a href="{{ route('internal-requests.create') }}" class="btn-primary-erpro">
                    <i class="bi bi-building-add"></i> Nova solicitacao interna
                </a>
            @endif
        @endauth
        <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
            <i class="bi bi-arrow-clockwise"></i> Atualizar
        </a>
    </div>
</div>

<div id="conversationStats">
    @include('conversations.partials.stats-cards')
</div>

<div id="myConversationsBlock">
    @include('conversations.partials.my-conversations')
</div>

<div id="conversationFiltersBlock" class="erpro-card mb-3">
    <form method="GET" action="{{ route('conversations.index') }}" class="row g-3 align-items-end">
        <div class="col-md-4">
            <label class="form-label-erpro">Buscar</label>
            <input type="text" name="search" value="{{ $search }}" class="form-control-erpro" placeholder="Nome, telefone ou ultima mensagem">
        </div>
        <div class="col-md-3">
            <label class="form-label-erpro">Filtro</label>
            <select name="filter" class="form-control-erpro">
                <option value="all" @selected($filter === 'all')>Todos</option>
                <option value="mine" @selected($filter === 'mine')>Meus atendimentos</option>
                <option value="waiting" @selected($filter === 'waiting')>Aguardando</option>
                <option value="open" @selected($filter === 'open')>Abertas</option>
                <option value="closed" @selected($filter === 'closed')>Encerradas</option>
                <option value="internal" @selected($filter === 'internal')>Interno portal</option>
                <option value="external" @selected($filter === 'external')>Externo</option>
                <option value="tickets" @selected($filter === 'tickets')>Chamados / tickets</option>
                <option value="unassigned" @selected($filter === 'unassigned')>Sem responsavel</option>
                <option value="outside_hours" @selected($filter === 'outside_hours')>Fora do horario</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label-erpro">Departamento</label>
            <select name="department_id" class="form-control-erpro">
                <option value="">Todos</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((int) $departmentId === $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn-primary-erpro w-100 justify-content-center">
                <i class="bi bi-search"></i> Filtrar
            </button>
        </div>
    </form>
</div>

<div id="conversationListBlock">
    @include('conversations.partials.conversation-list', ['conversations' => $conversations])
</div>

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

    setInterval(refreshConversationIndex, 15000);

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
