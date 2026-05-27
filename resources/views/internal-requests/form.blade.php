@extends('layouts.painel')
@section('title', 'Nova Solicitacao Interna')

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

<div class="erpro-card">
    <form method="POST" action="{{ route('internal-requests.store') }}">
        @csrf

        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label-erpro">Tipo</label>
                <select name="request_type" id="internalRequestType" class="form-control-erpro" required>
                    <option value="request" @selected(old('request_type', 'request') === 'request')>Solicitacao interna</option>
                    <option value="ticket" @selected(old('request_type') === 'ticket')>Chamado / ticket</option>
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label-erpro">Departamento destino</label>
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
            <div class="col-md-3">
                <label class="form-label-erpro">Prioridade</label>
                <select name="priority" class="form-control-erpro" required>
                    @foreach(\App\Models\Conversation::priorityOptions() as $value => $label)
                        <option value="{{ $value }}" @selected(old('priority', 'normal') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Assunto</label>
                <input type="text" name="subject" class="form-control-erpro" value="{{ old('subject') }}" required>
            </div>
            <div id="ticketFields" class="col-12" style="display:none;">
                <div style="padding:16px;border:1px solid #dbeafe;border-radius:16px;background:linear-gradient(180deg,#f8fbff 0%,#eff6ff 100%);">
                    <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap;margin-bottom:14px;">
                        <div>
                            <strong style="display:block;font-size:15px;color:#0f172a;">Dados tecnicos do chamado</strong>
                            <div style="font-size:12px;color:#475569;margin-top:4px;">
                                Informe o ambiente afetado e, se existir, a etiqueta ou identificacao do equipamento.
                            </div>
                        </div>
                        <span class="badge-erpro badge-blue">Chamado interno</span>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label-erpro">Ambiente / local</label>
                            <input
                                type="text"
                                name="ticket_location"
                                id="internalTicketLocation"
                                class="form-control-erpro"
                                value="{{ old('ticket_location') }}"
                                placeholder="Ex.: Laboratorio de Informatica 1, sala 8, secretaria"
                            >
                            <div style="font-size:12px;color:#6b7280;margin-top:6px;">
                                Use o nome da sala, laboratorio, setor ou outro ponto de referencia.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Equipamento / etiqueta</label>
                            <input
                                type="text"
                                name="ticket_equipment"
                                id="internalTicketEquipment"
                                class="form-control-erpro"
                                value="{{ old('ticket_equipment') }}"
                                placeholder="Ex.: L232-01-01, patrimonio 45821, impressora secretaria"
                            >
                            <div style="font-size:12px;color:#6b7280;margin-top:6px;">
                                Preferencialmente informe a etiqueta do dispositivo. Isso evita a necessidade de cadastrar todo o parque agora.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label-erpro" id="internalRequestBodyLabel">Descricao da solicitacao</label>
                <textarea name="body" rows="7" class="form-control-erpro" required>{{ old('body') }}</textarea>
                <div id="internalRequestBodyHelp" style="font-size:12px;color:#6b7280;margin-top:6px;">
                    Esse texto sera a primeira mensagem da conversa interna ou do chamado.
                </div>
            </div>
            <div class="col-12">
                <div id="ticketHint" style="display:none;padding:12px 14px;border:1px solid #dbeafe;border-radius:12px;background:#eff6ff;font-size:12px;color:#1e3a8a;">
                    Os chamados ficam visiveis no modulo de tickets apenas para administradores, gestores e usuarios vinculados a departamentos habilitados para chamados, como TI e Suporte.
                </div>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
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
        const ticketLocationField = document.getElementById('internalTicketLocation');
        const pageTitle = document.getElementById('internalRequestTitle');
        const pageIntro = document.getElementById('internalRequestIntro');
        const bodyLabel = document.getElementById('internalRequestBodyLabel');
        const bodyHelp = document.getElementById('internalRequestBodyHelp');

        function refreshTicketState() {
            const isTicket = typeField?.value === 'ticket';
            if (ticketHint) {
                ticketHint.style.display = isTicket ? 'block' : 'none';
            }
            if (ticketFields) {
                ticketFields.style.display = isTicket ? 'block' : 'none';
            }
            if (ticketLocationField) {
                ticketLocationField.required = isTicket;
            }
            if (pageTitle) {
                pageTitle.textContent = isTicket ? 'Novo chamado interno' : 'Nova solicitacao interna';
            }
            if (pageIntro) {
                pageIntro.textContent = isTicket
                    ? 'Registre um chamado interno com ambiente e identificacao do equipamento para facilitar o atendimento tecnico.'
                    : 'Abra uma demanda interna para outro departamento sem depender do WhatsApp pessoal.';
            }
            if (bodyLabel) {
                bodyLabel.textContent = isTicket ? 'Descricao tecnica do problema' : 'Descricao da solicitacao';
            }
            if (bodyHelp) {
                bodyHelp.textContent = isTicket
                    ? 'Descreva o problema, sintomas, impacto e o que ja foi testado. Esse texto vira a primeira mensagem do chamado.'
                    : 'Esse texto sera a primeira mensagem da conversa interna ou do chamado.';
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
        }

        typeField?.addEventListener('change', refreshTicketState);
        refreshTicketState();
    });
</script>
@endpush
