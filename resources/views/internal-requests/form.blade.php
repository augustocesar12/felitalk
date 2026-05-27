@extends('layouts.painel')
@section('title', 'Nova Solicitacao Interna')

@php
    $oldRequestType = old('request_type', 'request');
    $oldContactId = old('contact_id');
    $contactOptions = $contacts->map(function ($contact) {
        $labelParts = array_filter([
            $contact->name,
            $contact->phone,
            $contact->email,
        ]);

        return [
            'id' => $contact->id,
            'label' => implode(' - ', $labelParts),
            'name' => $contact->name,
            'phone' => $contact->phone,
            'email' => $contact->email,
            'type' => \App\Models\Contact::typeLabel($contact->contact_type),
        ];
    });
@endphp

@section('content')
<div class="page-header">
    <div>
        <h1 id="internalRequestTitle">Nova solicitacao interna</h1>
        <p id="internalRequestIntro">Abra uma demanda interna para outro departamento sem depender do WhatsApp pessoal.</p>
    </div>
    <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card" style="padding:0;overflow:hidden;">
    <form method="POST" action="{{ route('internal-requests.store') }}">
        @csrf

        <div style="padding:24px 24px 18px;background:linear-gradient(135deg,#f8fbff 0%,#eef4ff 55%,#f8fafc 100%);border-bottom:1px solid #dbe5f1;">
            <div style="display:flex;justify-content:space-between;gap:18px;flex-wrap:wrap;align-items:flex-start;">
                <div style="max-width:760px;">
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
                        <span class="badge-erpro badge-blue">Portal interno</span>
                        <span id="ticketModeBadge" class="badge-erpro badge-yellow" style="display:none;">Fluxo de chamado tecnico</span>
                    </div>
                    <strong style="display:block;font-size:24px;line-height:1.2;color:#0f172a;" id="summaryHeadline">Abertura guiada de atendimento</strong>
                    <div id="summaryText" style="margin-top:8px;font-size:14px;color:#475569;line-height:1.6;">
                        Preencha o essencial da demanda e direcione para o departamento correto. Para chamados tecnicos, informe cliente, sala, ambiente e equipamento para facilitar a triagem.
                    </div>
                    <div id="openingSteps" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;">
                        <div style="display:flex;align-items:center;gap:8px;padding:10px 12px;border:1px solid #dbe5f1;border-radius:999px;background:rgba(255,255,255,0.86);font-size:12px;color:#334155;">
                            <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:999px;background:#dbeafe;color:#1d4ed8;font-weight:700;">1</span>
                            Identifique o chamado
                        </div>
                        <div id="openingStepCustomer" style="display:flex;align-items:center;gap:8px;padding:10px 12px;border:1px solid #dbe5f1;border-radius:999px;background:rgba(255,255,255,0.86);font-size:12px;color:#334155;">
                            <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:999px;background:#dbeafe;color:#1d4ed8;font-weight:700;">2</span>
                            Informe o cliente
                        </div>
                        <div id="openingStepLocation" style="display:flex;align-items:center;gap:8px;padding:10px 12px;border:1px solid #dbe5f1;border-radius:999px;background:rgba(255,255,255,0.86);font-size:12px;color:#334155;">
                            <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:999px;background:#dbeafe;color:#1d4ed8;font-weight:700;">3</span>
                            Registre local e equipamento
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;padding:10px 12px;border:1px solid #dbe5f1;border-radius:999px;background:rgba(255,255,255,0.86);font-size:12px;color:#334155;">
                            <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:999px;background:#dbeafe;color:#1d4ed8;font-weight:700;">4</span>
                            Descreva o problema
                        </div>
                    </div>
                </div>
                <div style="min-width:280px;flex:1;max-width:360px;padding:16px;border:1px solid #dbeafe;border-radius:18px;background:rgba(255,255,255,0.82);box-shadow:0 8px 20px rgba(15,23,42,0.04);">
                    <div style="font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#64748b;">Checklist rapido</div>
                    <div style="display:grid;gap:8px;margin-top:12px;font-size:13px;color:#334155;">
                        <div><i class="bi bi-check2-circle" style="color:#2563eb;"></i> Defina o tipo de atendimento</div>
                        <div><i class="bi bi-check2-circle" style="color:#2563eb;"></i> Escolha o departamento de destino</div>
                        <div id="ticketChecklistCustomer"><i class="bi bi-check2-circle" style="color:#2563eb;"></i> Vincule ou informe o cliente</div>
                        <div id="ticketChecklistLocation"><i class="bi bi-check2-circle" style="color:#2563eb;"></i> Registre sala, ambiente e equipamento</div>
                    </div>
                    <div id="lightGuidanceBox" style="margin-top:14px;padding:12px;border:1px dashed #bfdbfe;border-radius:14px;background:#f8fbff;font-size:12px;color:#475569;line-height:1.6;">
                        Dica: se nao souber tudo agora, comece por <strong>cliente</strong> e <strong>ambiente</strong>. O restante pode ser complementado no atendimento.
                    </div>
                </div>
            </div>
        </div>

        <div style="padding:24px;display:grid;gap:18px;">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label-erpro">Tipo de abertura</label>
                    <select name="request_type" id="internalRequestType" class="form-control-erpro" required>
                        <option value="request" @selected($oldRequestType === 'request')>Solicitacao interna</option>
                        <option value="ticket" @selected($oldRequestType === 'ticket')>Chamado / ticket</option>
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label-erpro">Departamento responsavel</label>
                    <select name="department_id" id="internalRequestDepartment" class="form-control-erpro" required>
                        <option value="">Selecione</option>
                        @foreach($departments as $department)
                            <option
                                value="{{ $department->id }}"
                                data-ticket-enabled="{{ $department->is_ticket_department ? '1' : '0' }}"
                                data-internal-enabled="{{ $department->is_internal_entry ? '1' : '0' }}"
                                @selected((string) old('department_id') === (string) $department->id)
                            >{{ $department->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label-erpro">Prioridade</label>
                    <select name="priority" class="form-control-erpro" required>
                        @foreach(\App\Models\Conversation::priorityOptions() as $value => $label)
                            <option value="{{ $value }}" @selected(old('priority', 'normal') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label-erpro">Canal</label>
                    <input type="text" class="form-control-erpro" value="Portal interno" disabled>
                </div>
            </div>

            <div style="border:1px solid #e5e7eb;border-radius:20px;background:#fff;padding:22px;">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;margin-bottom:16px;">
                    <div>
                        <strong style="display:block;font-size:18px;color:#0f172a;">Identificacao do chamado</strong>
                        <div style="font-size:13px;color:#64748b;margin-top:4px;">Use um assunto objetivo e um contexto que ajude a equipe a operar sem precisar voltar ao solicitante.</div>
                    </div>
                    <span class="badge-erpro badge-gray">Campos base</span>
                </div>
                <div style="margin-bottom:16px;padding:12px 14px;border:1px solid #e5e7eb;border-radius:14px;background:#f8fafc;font-size:12px;color:#475569;line-height:1.6;">
                    Exemplo bom: <strong>Computador do laboratorio 2 sem rede</strong>. Evite assuntos genéricos como <strong>Ajuda</strong> ou <strong>Problema urgente</strong>.
                </div>
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label-erpro">Assunto</label>
                        <input type="text" name="subject" class="form-control-erpro" value="{{ old('subject') }}" placeholder="Ex.: Computador do laboratorio 2 sem rede" required>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label-erpro">Resumo operacional</label>
                        <input type="text" class="form-control-erpro" id="ticketSummaryPreview" value="Ainda sem resumo automatico." disabled>
                    </div>
                </div>
            </div>

            <div id="ticketExperienceFields" style="display:none;border:1px solid #dbeafe;border-radius:20px;background:linear-gradient(180deg,#fbfdff 0%,#f8fbff 100%);padding:22px;">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;margin-bottom:16px;">
                    <div>
                        <strong style="display:block;font-size:18px;color:#0f172a;">Cliente e contexto de atendimento</strong>
                        <div style="font-size:13px;color:#64748b;margin-top:4px;">Vincule um contato ja cadastrado ou informe manualmente quem esta sendo atendido. Isso deixa o chamado mais proximo de um help desk completo.</div>
                    </div>
                    <span class="badge-erpro badge-blue">Cadastro do solicitante final</span>
                </div>
                <div style="margin-bottom:16px;padding:12px 14px;border:1px solid #dbeafe;border-radius:14px;background:#fff;font-size:12px;color:#475569;line-height:1.6;">
                    Se o chamado foi aberto por um colaborador para outra pessoa, use aqui o <strong>cliente final afetado</strong>. O campo <strong>Aberto por</strong> continua sendo o usuario logado.
                </div>

                <div class="row g-3">
                    <div class="col-lg-6">
                        <div style="height:100%;padding:18px;border:1px solid #dbeafe;border-radius:18px;background:#fff;">
                            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center;">
                                <strong style="font-size:15px;color:#0f172a;">Buscar cliente cadastrado</strong>
                                <span style="font-size:12px;color:#64748b;">{{ $contacts->count() }} contatos carregados</span>
                            </div>
                            <div style="margin-top:12px;">
                                <label class="form-label-erpro">Pesquisar por nome, telefone ou e-mail</label>
                                <input type="text" id="ticketContactSearch" class="form-control-erpro" placeholder="Ex.: Maria, 5511..., secretaria@...">
                            </div>
                            <div style="margin-top:12px;">
                                <label class="form-label-erpro">Cliente cadastrado</label>
                                <select name="contact_id" id="ticketContactSelect" class="form-control-erpro" size="7">
                                    <option value="">Nenhum cliente selecionado</option>
                                    @foreach($contactOptions as $contactOption)
                                        <option
                                            value="{{ $contactOption['id'] }}"
                                            data-name="{{ $contactOption['name'] }}"
                                            data-phone="{{ $contactOption['phone'] }}"
                                            data-email="{{ $contactOption['email'] }}"
                                            data-type="{{ $contactOption['type'] }}"
                                            @selected((string) $oldContactId === (string) $contactOption['id'])
                                        >{{ $contactOption['label'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div id="ticketSelectedContactCard" style="display:none;margin-top:14px;padding:14px;border:1px solid #dbeafe;border-radius:16px;background:#eff6ff;">
                                <div style="font-size:12px;color:#1d4ed8;text-transform:uppercase;letter-spacing:.04em;">Cliente vinculado</div>
                                <strong id="ticketSelectedContactName" style="display:block;font-size:15px;color:#0f172a;margin-top:6px;"></strong>
                                <div id="ticketSelectedContactMeta" style="font-size:13px;color:#334155;margin-top:6px;"></div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div style="height:100%;padding:18px;border:1px solid #e5e7eb;border-radius:18px;background:#fff;">
                            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center;">
                                <strong style="font-size:15px;color:#0f172a;">Informar cliente manualmente</strong>
                                <span class="badge-erpro badge-gray">Opcional se ja houver vinculo</span>
                            </div>
                            <div class="row g-3" style="margin-top:2px;">
                                <div class="col-12">
                                    <label class="form-label-erpro">Nome do cliente</label>
                                    <input type="text" name="customer_name" id="ticketCustomerName" class="form-control-erpro" value="{{ old('customer_name') }}" placeholder="Ex.: Patricia, aluno Joao, visitante da recepcao">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label-erpro">Telefone</label>
                                    <input type="text" name="customer_phone" id="ticketCustomerPhone" class="form-control-erpro" value="{{ old('customer_phone') }}" placeholder="Ex.: 11999999999 ou +5511999999999">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label-erpro">E-mail</label>
                                    <input type="email" name="customer_email" id="ticketCustomerEmail" class="form-control-erpro" value="{{ old('customer_email') }}" placeholder="Ex.: cliente@escola.br">
                                </div>
                            </div>
                            <div style="font-size:12px;color:#64748b;margin-top:10px;">
                                Se o telefone for informado, o sistema tenta vincular ou criar o contato automaticamente com DDI do Brasil quando necessario.
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div id="ticketFields" style="display:none;border:1px solid #dbeafe;border-radius:20px;background:#fff;padding:22px;">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;margin-bottom:16px;">
                    <div>
                        <strong style="display:block;font-size:18px;color:#0f172a;">Localizacao e ativo afetado</strong>
                        <div style="font-size:13px;color:#64748b;margin-top:4px;">Estruture o local como em uma central tecnica: ambiente, sala e equipamento ajudam muito na triagem e no SLA.</div>
                    </div>
                    <span class="badge-erpro badge-yellow">Dados tecnicos</span>
                </div>
                <div style="margin-bottom:16px;padding:12px 14px;border:1px solid #fef3c7;border-radius:14px;background:#fffbeb;font-size:12px;color:#713f12;line-height:1.6;">
                    Orientacao leve: <strong>Ambiente</strong> e <strong>Sala</strong> ajudam a localizar. <strong>Equipamento / etiqueta</strong> ajuda a identificar exatamente o ativo.
                </div>

                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label-erpro">Ambiente / setor</label>
                        <input
                            type="text"
                            name="ticket_environment"
                            id="internalTicketEnvironment"
                            class="form-control-erpro"
                            value="{{ old('ticket_environment') }}"
                            placeholder="Ex.: Laboratorio de Informatica 2, Secretaria, RH"
                        >
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-erpro">Sala / ponto de atendimento</label>
                        <input
                            type="text"
                            name="ticket_room"
                            id="internalTicketRoom"
                            class="form-control-erpro"
                            value="{{ old('ticket_room') }}"
                            placeholder="Ex.: Sala 08, bancada 4, recepcao"
                        >
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-erpro">Equipamento / etiqueta</label>
                        <input
                            type="text"
                            name="ticket_equipment"
                            id="internalTicketEquipment"
                            class="form-control-erpro"
                            value="{{ old('ticket_equipment') }}"
                            placeholder="Ex.: L232-01-01, patrimonio 45821, impressora secretaria"
                        >
                    </div>
                    <div class="col-12">
                        <label class="form-label-erpro">Referencia complementar de local</label>
                        <input
                            type="text"
                            name="ticket_location"
                            id="internalTicketLocation"
                            class="form-control-erpro"
                            value="{{ old('ticket_location') }}"
                            placeholder="Ex.: segundo andar, proximo ao projetor, maquina do canto"
                        >
                        <div style="font-size:12px;color:#6b7280;margin-top:6px;">
                            Esse campo complementa a localizacao. Se ambiente e sala forem preenchidos, o sistema monta um resumo automaticamente.
                        </div>
                    </div>
                </div>
            </div>

            <div style="border:1px solid #e5e7eb;border-radius:20px;background:#fff;padding:22px;">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;margin-bottom:16px;">
                    <div>
                        <strong style="display:block;font-size:18px;color:#0f172a;" id="internalRequestBodyLabel">Descricao da solicitacao</strong>
                        <div style="font-size:13px;color:#64748b;margin-top:4px;" id="internalRequestBodyHelp">
                            Esse texto sera a primeira mensagem da conversa interna ou do chamado.
                        </div>
                    </div>
                    <span class="badge-erpro badge-gray">Mensagem inicial</span>
                </div>
                <div id="bodyGuidance" style="margin-bottom:16px;padding:12px 14px;border:1px solid #e5e7eb;border-radius:14px;background:#f8fafc;font-size:12px;color:#475569;line-height:1.6;">
                    Sugestao: informe <strong>o que aconteceu</strong>, <strong>desde quando</strong>, <strong>quem foi impactado</strong> e <strong>se algo ja foi testado</strong>.
                </div>
                <textarea name="body" id="internalRequestBody" rows="9" class="form-control-erpro" placeholder="Descreva o problema, sintomas, impacto, urgencia e o que ja foi tentado." required>{{ old('body') }}</textarea>
            </div>

            <div id="ticketHint" style="display:none;padding:14px 16px;border:1px solid #dbeafe;border-radius:14px;background:#eff6ff;font-size:13px;color:#1e3a8a;">
                Os chamados aparecem na central de tickets e podem registrar ambiente, cliente, equipamento, historico e consumo de estoque. Usuarios de departamentos tecnicos conseguem operar a fila sem perder o contexto.
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;padding:0 24px 24px;">
            <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-send"></i> Abrir registro
            </button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const typeField = document.getElementById('internalRequestType');
        const departmentField = document.getElementById('internalRequestDepartment');
        const ticketHint = document.getElementById('ticketHint');
        const ticketFields = document.getElementById('ticketFields');
        const ticketExperienceFields = document.getElementById('ticketExperienceFields');
        const ticketLocationField = document.getElementById('internalTicketLocation');
        const ticketEnvironmentField = document.getElementById('internalTicketEnvironment');
        const ticketRoomField = document.getElementById('internalTicketRoom');
        const ticketEquipmentField = document.getElementById('internalTicketEquipment');
        const pageTitle = document.getElementById('internalRequestTitle');
        const pageIntro = document.getElementById('internalRequestIntro');
        const bodyLabel = document.getElementById('internalRequestBodyLabel');
        const bodyHelp = document.getElementById('internalRequestBodyHelp');
        const summaryHeadline = document.getElementById('summaryHeadline');
        const summaryText = document.getElementById('summaryText');
        const ticketModeBadge = document.getElementById('ticketModeBadge');
        const openingStepCustomer = document.getElementById('openingStepCustomer');
        const openingStepLocation = document.getElementById('openingStepLocation');
        const lightGuidanceBox = document.getElementById('lightGuidanceBox');
        const summaryPreview = document.getElementById('ticketSummaryPreview');
        const contactSearchField = document.getElementById('ticketContactSearch');
        const contactSelect = document.getElementById('ticketContactSelect');
        const selectedContactCard = document.getElementById('ticketSelectedContactCard');
        const selectedContactName = document.getElementById('ticketSelectedContactName');
        const selectedContactMeta = document.getElementById('ticketSelectedContactMeta');
        const customerNameField = document.getElementById('ticketCustomerName');
        const customerPhoneField = document.getElementById('ticketCustomerPhone');
        const customerEmailField = document.getElementById('ticketCustomerEmail');
        const bodyField = document.getElementById('internalRequestBody');
        const bodyGuidance = document.getElementById('bodyGuidance');
        const subjectField = document.querySelector('input[name="subject"]');

        function buildTicketSummary() {
            const subject = subjectField?.value?.trim() || 'Sem assunto';
            const environment = ticketEnvironmentField?.value?.trim() || 'ambiente nao informado';
            const room = ticketRoomField?.value?.trim();
            const equipment = ticketEquipmentField?.value?.trim();
            const customer = customerNameField?.value?.trim() || selectedContactName?.textContent?.trim();
            const segments = [subject + ' - ' + environment];

            if (room) {
                segments.push('sala ' + room);
            }

            if (equipment) {
                segments.push('equipamento ' + equipment);
            }

            if (customer) {
                segments.push('cliente ' + customer);
            }

            summaryPreview.value = segments.join(' | ');
        }

        function refreshSelectedContactCard() {
            const selectedOption = contactSelect?.selectedOptions?.[0];
            const hasContact = selectedOption && selectedOption.value !== '';

            if (!selectedContactCard || !selectedContactName || !selectedContactMeta) {
                return;
            }

            if (!hasContact) {
                selectedContactCard.style.display = 'none';
                selectedContactName.textContent = '';
                selectedContactMeta.textContent = '';
                buildTicketSummary();
                return;
            }

            selectedContactCard.style.display = 'block';
            selectedContactName.textContent = selectedOption.dataset.name || 'Contato selecionado';
            selectedContactMeta.textContent = [
                selectedOption.dataset.phone || '',
                selectedOption.dataset.email || '',
                selectedOption.dataset.type || ''
            ].filter(Boolean).join(' - ');
            buildTicketSummary();
        }

        function filterContacts() {
            const term = (contactSearchField?.value || '').trim().toLowerCase();

            if (!contactSelect) {
                return;
            }

            Array.from(contactSelect.options).forEach((option, index) => {
                if (index === 0) {
                    option.hidden = false;
                    return;
                }

                const haystack = [
                    option.textContent,
                    option.dataset.name,
                    option.dataset.phone,
                    option.dataset.email,
                    option.dataset.type,
                ].join(' ').toLowerCase();

                option.hidden = term !== '' && !haystack.includes(term);
            });
        }

        function refreshTicketState() {
            const isTicket = typeField?.value === 'ticket';

            if (ticketHint) {
                ticketHint.style.display = isTicket ? 'block' : 'none';
            }
            if (ticketFields) {
                ticketFields.style.display = isTicket ? 'block' : 'none';
            }
            if (ticketExperienceFields) {
                ticketExperienceFields.style.display = isTicket ? 'block' : 'none';
            }
            if (ticketModeBadge) {
                ticketModeBadge.style.display = isTicket ? 'inline-flex' : 'none';
            }
            if (ticketLocationField) {
                ticketLocationField.required = false;
            }
            if (ticketEnvironmentField) {
                ticketEnvironmentField.required = false;
            }
            if (ticketRoomField) {
                ticketRoomField.required = false;
            }
            if (pageTitle) {
                pageTitle.textContent = isTicket ? 'Novo chamado interno' : 'Nova solicitacao interna';
            }
            if (pageIntro) {
                pageIntro.textContent = isTicket
                    ? 'Registre um chamado interno com cliente, ambiente, sala e identificacao do equipamento para agilizar a triagem tecnica.'
                    : 'Abra uma demanda interna para outro departamento sem depender do WhatsApp pessoal.';
            }
            if (summaryHeadline) {
                summaryHeadline.textContent = isTicket
                    ? 'Abertura estruturada de chamado tecnico'
                    : 'Abertura guiada de atendimento';
            }
            if (summaryText) {
                summaryText.textContent = isTicket
                    ? 'Preencha o chamado de forma guiada: primeiro identifique o caso, depois informe cliente, localizacao e detalhes tecnicos. Assim a triagem fica mais rapida sem deixar a tela pesada.'
                    : 'Preencha o essencial da demanda e direcione para o departamento correto. Para chamados tecnicos, informe cliente, sala, ambiente e equipamento para facilitar a triagem.';
            }
            if (openingStepCustomer) {
                openingStepCustomer.style.display = isTicket ? 'inline-flex' : 'none';
            }
            if (openingStepLocation) {
                openingStepLocation.style.display = isTicket ? 'inline-flex' : 'none';
            }
            if (lightGuidanceBox) {
                lightGuidanceBox.innerHTML = isTicket
                    ? 'Dica: se nao souber tudo agora, comece por <strong>cliente</strong> e <strong>ambiente</strong>. O restante pode ser complementado no atendimento.'
                    : 'Dica: use um <strong>assunto direto</strong> e uma <strong>descricao clara</strong> para o departamento entender a demanda sem retrabalho.';
            }
            if (bodyLabel) {
                bodyLabel.textContent = isTicket ? 'Descricao tecnica do problema' : 'Descricao da solicitacao';
            }
            if (bodyHelp) {
                bodyHelp.textContent = isTicket
                    ? 'Descreva sintomas, impacto, urgencia e o que ja foi testado. Esse texto vira a primeira mensagem do chamado.'
                    : 'Esse texto sera a primeira mensagem da conversa interna ou do chamado.';
            }
            if (bodyGuidance) {
                bodyGuidance.innerHTML = isTicket
                    ? 'Sugestao: informe <strong>o que aconteceu</strong>, <strong>desde quando</strong>, <strong>quem foi impactado</strong> e <strong>se algo ja foi testado</strong>.'
                    : 'Sugestao: explique <strong>o que voce precisa</strong>, <strong>para quando</strong> e <strong>qual contexto</strong> o departamento deve considerar.';
            }

            if (!departmentField) return;

            Array.from(departmentField.options).forEach((option) => {
                if (!option.value) return;

                const ticketEnabled = option.dataset.ticketEnabled === '1';
                const internalEnabled = option.dataset.internalEnabled === '1';
                option.hidden = isTicket ? !ticketEnabled : !internalEnabled;
            });

            const selectedOption = departmentField.selectedOptions[0];
            if (
                selectedOption
                && (
                    (isTicket && selectedOption.dataset.ticketEnabled !== '1')
                    || (!isTicket && selectedOption.dataset.internalEnabled !== '1')
                )
            ) {
                departmentField.value = '';
            }

            buildTicketSummary();
        }

        typeField?.addEventListener('change', refreshTicketState);
        contactSearchField?.addEventListener('input', filterContacts);
        contactSelect?.addEventListener('change', refreshSelectedContactCard);

        [ticketEnvironmentField, ticketRoomField, ticketEquipmentField, customerNameField, customerPhoneField, customerEmailField, bodyField, subjectField]
            .forEach((field) => field?.addEventListener('input', buildTicketSummary));

        refreshTicketState();
        filterContacts();
        refreshSelectedContactCard();
        buildTicketSummary();
    });
</script>
@endpush
