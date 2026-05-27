@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Departamento' : 'Novo Departamento')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar departamento' : 'Novo departamento' }}</h1>
        <p>{{ $limitedDepartmentManagerAccess ? 'Atualize as variaveis personalizadas usadas nas mensagens do seu departamento.' : 'Defina a estrutura entre setores e como a hierarquia funciona na operacao.' }}</p>
    </div>
    <a href="{{ route('settings.departments.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form method="POST" action="{{ $isEdit ? route('settings.departments.update', $department) : route('settings.departments.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $department->name) }}" required @disabled($limitedDepartmentManagerAccess)>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Slug</label>
                <input type="text" name="slug" class="form-control-erpro" value="{{ old('slug', $department->slug) }}" placeholder="Preenchimento automatico se deixar em branco" @disabled($limitedDepartmentManagerAccess)>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Hierarquia / area</label>
                <input type="text" name="hierarchy_name" class="form-control-erpro" value="{{ old('hierarchy_name', $department->hierarchy_name) }}" placeholder="Ex.: Operacoes, Academico, Diretoria" @disabled($limitedDepartmentManagerAccess)>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">E-mail do departamento</label>
                <input type="email" name="notification_email" class="form-control-erpro" value="{{ old('notification_email', $department->notification_email) }}" placeholder="Ex.: e232adm@cps.sp.gov.br" @disabled($limitedDepartmentManagerAccess)>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado para notificar solicitacoes internas e chamados encaminhados a este departamento.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Departamento pai</label>
                <select name="parent_department_id" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>
                    <option value="">Sem departamento pai</option>
                    @foreach($parents as $parent)
                        <option value="{{ $parent->id }}" @selected((string) old('parent_department_id', $department->parent_department_id) === (string) $parent->id)>{{ $parent->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Ordem</label>
                <input type="number" name="sort_order" class="form-control-erpro" value="{{ old('sort_order', $department->sort_order ?? 0) }}" min="0" max="9999" @disabled($limitedDepartmentManagerAccess)>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Ativo</label>
                <select name="is_active" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>
                    <option value="1" @selected((string) old('is_active', (int) $department->is_active) === '1')>Sim</option>
                    <option value="0" @selected((string) old('is_active', (int) $department->is_active) === '0')>Nao</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Aparece no menu do cliente</label>
                <select name="is_public_entry" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>
                    <option value="1" @selected((string) old('is_public_entry', (int) ($department->is_public_entry ?? true)) === '1')>Sim, pode aparecer em menus e entrada automatica</option>
                    <option value="0" @selected((string) old('is_public_entry', (int) ($department->is_public_entry ?? true)) === '0')>Nao, so recebe por encaminhamento interno</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Use <strong>Nao</strong> para setores internos, como Direcao ou coordenacoes secundarias, que nao devem ser escolhidos diretamente pelo cliente.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Recebe atendimento interno direto</label>
                <select name="is_internal_entry" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>
                    <option value="1" @selected((string) old('is_internal_entry', (int) ($department->is_internal_entry ?? false)) === '1')>Sim, pode aparecer no menu interno</option>
                    <option value="0" @selected((string) old('is_internal_entry', (int) ($department->is_internal_entry ?? false)) === '0')>Nao, so recebe por encaminhamento interno/manual</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Use <strong>Sim</strong> para setores como RH, TI ou coordenacoes internas que devem aparecer na triagem de colaboradores e professores.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Departamento do modulo de chamados</label>
                <select name="is_ticket_department" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>
                    <option value="1" @selected((string) old('is_ticket_department', (int) ($department->is_ticket_department ?? false)) === '1')>Sim, este setor recebe chamados/tickets</option>
                    <option value="0" @selected((string) old('is_ticket_department', (int) ($department->is_ticket_department ?? false)) === '0')>Nao, este setor nao participa do modulo de tickets</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Ative para setores como TI, Suporte, Help Desk e Infraestrutura.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Exibir nome do atendente nas mensagens</label>
                <select name="show_attendant_name_on_messages" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>
                    <option value="1" @selected((string) old('show_attendant_name_on_messages', (int) ($department->show_attendant_name_on_messages ?? true)) === '1')>Sim, mostrar atendente e departamento</option>
                    <option value="0" @selected((string) old('show_attendant_name_on_messages', (int) ($department->show_attendant_name_on_messages ?? true)) === '0')>Nao, mostrar apenas o departamento</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Este e o padrao do setor. Cada atendente pode manter esse padrao ou sobrescrever no proprio cadastro.
                </div>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Descricao</label>
                <textarea name="description" rows="3" class="form-control-erpro" @disabled($limitedDepartmentManagerAccess)>{{ old('description', $department->description) }}</textarea>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Variaveis personalizadas do departamento</label>
                <textarea name="custom_message_variables" rows="6" class="form-control-erpro" placeholder="secretaria_email = secretaria@escola.com&#10;{departament} = Coordenação&#10;coordenador = Augusto">{{ old('custom_message_variables', $department->custom_message_variables) }}</textarea>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Uma variavel por linha no formato <code>alias = valor</code>. Você pode cadastrar como <code>alias</code>, <code>{alias}</code> ou <code>@{{alias}}</code>. Elas ficam disponiveis em templates e mensagens como <code>{secretaria_email}</code>, <code>@{{secretaria_email}}</code> e no chat como <code>/secretaria_email</code>.
                </div>
            </div>

            @if($limitedDepartmentManagerAccess)
                <div class="col-12">
                    <div class="alert-erpro alert-info-erpro">
                        <i class="bi bi-info-circle"></i> Seu perfil pode editar apenas as variaveis personalizadas deste departamento.
                    </div>
                </div>
            @endif

            <div class="col-12" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <h3 style="font-size:16px;margin:4px 0 0;">SLA e escalonamento</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Defina prazos para primeira resposta do departamento e do atendente responsavel. Esses dados alimentam os relatórios e a futura rotina de escalonamento automatizado.
                </div>
            </div>

            <div class="col-md-3" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Primeira resposta do departamento</label>
                <input type="number" name="sla_department_first_response_minutes" class="form-control-erpro" value="{{ old('sla_department_first_response_minutes', $department->sla_department_first_response_minutes) }}" min="1" max="10080" placeholder="Ex.: 120">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Em minutos.</div>
            </div>
            <div class="col-md-3" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Avisar responsavel apos</label>
                <input type="number" name="sla_notify_responsible_after_minutes" class="form-control-erpro" value="{{ old('sla_notify_responsible_after_minutes', $department->sla_notify_responsible_after_minutes) }}" min="1" max="10080" placeholder="Ex.: 90">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Em minutos.</div>
            </div>
            <div class="col-md-3" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Avisar atendente apos</label>
                <input type="number" name="sla_notify_attendant_after_minutes" class="form-control-erpro" value="{{ old('sla_notify_attendant_after_minutes', $department->sla_notify_attendant_after_minutes) }}" min="1" max="10080" placeholder="Ex.: 60">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Em minutos.</div>
            </div>
            <div class="col-md-3" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <label class="form-label-erpro">SLA do atendente</label>
                <div class="form-control-erpro" style="display:flex;align-items:center;min-height:42px;background:#f8fafc;color:#475569;">
                    Usa o mesmo prazo da primeira resposta do departamento.
                </div>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Regra unificada para evitar divergencia.</div>
            </div>

            <div class="col-12" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                <h3 style="font-size:16px;margin:4px 0 0;">Horario do departamento</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Defina quando esse departamento recebe atendimento e quando notificacoes por transferencia podem ser disparadas para os responsaveis dele.
                </div>
            </div>

            <div class="col-12" @if($limitedDepartmentManagerAccess) style="display:none;" @endif>
                @foreach($weekDays as $day => $label)
                    @php
                        $row = $businessHours[$day] ?? ['is_closed' => false, 'intervals' => []];
                        $intervals = old("business_hours.$day.intervals", $row['intervals']);
                        if (empty($intervals)) {
                            $intervals = [['opens_at' => null, 'closes_at' => null]];
                        }
                    @endphp
                    <div class="erpro-card" style="padding:16px;margin-bottom:12px;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                            <div>
                                <strong style="display:block;font-size:15px;">{{ $label }}</strong>
                                <div style="font-size:12px;color:#6b7280;">Defina um ou mais intervalos de atendimento para este dia.</div>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;">
                                <input type="hidden" name="business_hours[{{ $day }}][is_closed]" value="0">
                                <label style="display:flex;align-items:center;gap:8px;font-size:14px;">
                                    <input type="checkbox" class="js-day-closed-toggle" name="business_hours[{{ $day }}][is_closed]" value="1" @checked(old("business_hours.$day.is_closed", $row['is_closed'] ? '1' : '0') === '1')>
                                    <span>Fechado neste dia</span>
                                </label>
                            </div>
                        </div>

                        <div class="js-day-intervals" data-day="{{ $day }}" style="margin-top:12px;">
                            @foreach($intervals as $index => $interval)
                                <div class="js-interval-row" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;">
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Abre</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][opens_at]" class="form-control-erpro" value="{{ $interval['opens_at'] ?? null }}">
                                    </div>
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Fecha</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][closes_at]" class="form-control-erpro" value="{{ $interval['closes_at'] ?? null }}">
                                    </div>
                                    <button type="button" class="btn-outline-erpro js-remove-interval" style="padding:9px 12px;">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            @endforeach
                        </div>

                        <button type="button" class="btn-outline-erpro js-add-interval" data-day="{{ $day }}" style="margin-top:4px;">
                            <i class="bi bi-plus-lg"></i> Adicionar intervalo
                        </button>
                    </div>
                @endforeach
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.departments.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
    function bindDepartmentIntervalActions() {
        document.querySelectorAll('.js-add-interval').forEach((button) => {
            button.addEventListener('click', function () {
                const day = this.dataset.day;
                const container = document.querySelector(`.js-day-intervals[data-day="${day}"]`);
                if (!container) return;

                const index = container.querySelectorAll('.js-interval-row').length;
                const wrapper = document.createElement('div');
                wrapper.className = 'js-interval-row';
                wrapper.style.cssText = 'display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;';
                wrapper.innerHTML = `
                    <div style="min-width:180px;flex:1 1 180px;">
                        <label class="form-label-erpro">Abre</label>
                        <input type="time" name="business_hours[${day}][intervals][${index}][opens_at]" class="form-control-erpro">
                    </div>
                    <div style="min-width:180px;flex:1 1 180px;">
                        <label class="form-label-erpro">Fecha</label>
                        <input type="time" name="business_hours[${day}][intervals][${index}][closes_at]" class="form-control-erpro">
                    </div>
                    <button type="button" class="btn-outline-erpro js-remove-interval" style="padding:9px 12px;">
                        <i class="bi bi-trash"></i>
                    </button>
                `;
                container.appendChild(wrapper);
                bindDepartmentRemoveButtons(wrapper);
            });
        });

        document.querySelectorAll('.js-day-closed-toggle').forEach((toggle) => {
            const dayCard = toggle.closest('.erpro-card');
            const intervals = dayCard?.querySelector('.js-day-intervals');
            const addButton = dayCard?.querySelector('.js-add-interval');

            const refresh = () => {
                const disabled = toggle.checked;
                intervals?.querySelectorAll('input[type="time"]').forEach((input) => input.disabled = disabled);
                if (addButton) addButton.disabled = disabled;
            };

            toggle.addEventListener('change', refresh);
            refresh();
        });
    }

    function bindDepartmentRemoveButtons(scope = document) {
        scope.querySelectorAll('.js-remove-interval').forEach((button) => {
            if (button.dataset.bound === '1') return;
            button.dataset.bound = '1';

            button.addEventListener('click', function () {
                const container = this.closest('.js-day-intervals');
                const row = this.closest('.js-interval-row');
                if (!container || !row) return;

                if (container.querySelectorAll('.js-interval-row').length === 1) {
                    row.querySelectorAll('input').forEach((input) => input.value = '');
                    return;
                }

                row.remove();
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindDepartmentIntervalActions();
        bindDepartmentRemoveButtons();
    });
</script>
@endpush
