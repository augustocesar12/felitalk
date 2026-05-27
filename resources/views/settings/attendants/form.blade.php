@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Atendente' : 'Novo Atendente')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar atendente' : 'Novo atendente' }}</h1>
        <p>Cadastre o usuario e defina em quais departamentos ele atua e qual a hierarquia dele em cada um.</p>
    </div>
    <a href="{{ route('settings.attendants.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    @if($isEdit)
        <div style="display:flex;justify-content:flex-end;gap:10px;margin-bottom:18px;">
            <form method="POST" action="{{ route('settings.attendants.resend-welcome', $user) }}">
                @csrf
                <button type="submit" class="btn-outline-erpro">
                    <i class="bi bi-envelope-arrow-up"></i> Reenviar boas-vindas e troca de senha
                </button>
            </form>
        </div>
    @endif
    <form method="POST" action="{{ $isEdit ? route('settings.attendants.update', $user) : route('settings.attendants.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $user->name) }}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" class="form-control-erpro" value="{{ old('email', $user->email) }}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">WhatsApp para notificacoes</label>
                <input type="text" name="phone" class="form-control-erpro" value="{{ old('phone', $user->phone) }}" placeholder="Ex.: 11999999999, 5511999999999 ou +5511999999999">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado para avisos de transferencia quando o atendimento for enviado diretamente para este atendente ou para um departamento em que ele seja responsavel. Se informar sem DDI, o sistema completa com 55.
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Perfil do sistema</label>
                <select name="role" class="form-control-erpro" required>
                    @foreach([
                        \App\Models\User::ROLE_ADMIN => 'Admin',
                        \App\Models\User::ROLE_MANAGER => 'Gestor',
                        \App\Models\User::ROLE_RESPONSIBLE => 'Responsavel',
                        \App\Models\User::ROLE_ATTENDANT => 'Atendente',
                        \App\Models\User::ROLE_VIEWER => 'Visualizador',
                    ] as $value => $label)
                        <option value="{{ $value }}" @selected(old('role', $user->role) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Senha {{ $isEdit ? '(opcional)' : '' }}</label>
                <input type="password" name="password" class="form-control-erpro" autocomplete="new-password" {{ $isEdit ? '' : 'required' }}>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    {{ $isEdit ? 'Preencha apenas se quiser trocar a senha atual.' : 'Minimo de 6 caracteres. O usuario tambem recebera um link de definicao de senha por e-mail.' }}
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Ativo</label>
                <select name="is_active" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_active', (int) $user->is_active) === '1')>Sim</option>
                    <option value="0" @selected((string) old('is_active', (int) $user->is_active) === '0')>Nao</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Nome do atendente nas mensagens</label>
                <select name="show_attendant_name_on_messages" class="form-control-erpro">
                    <option value="inherit" @selected(old('show_attendant_name_on_messages', $user->show_attendant_name_on_messages === null ? 'inherit' : ((int) $user->show_attendant_name_on_messages === 1 ? '1' : '0')) === 'inherit')>Usar padrao do departamento</option>
                    <option value="1" @selected(old('show_attendant_name_on_messages', $user->show_attendant_name_on_messages === null ? 'inherit' : ((int) $user->show_attendant_name_on_messages === 1 ? '1' : '0')) === '1')>Exibir nome do atendente</option>
                    <option value="0" @selected(old('show_attendant_name_on_messages', $user->show_attendant_name_on_messages === null ? 'inherit' : ((int) $user->show_attendant_name_on_messages === 1 ? '1' : '0')) === '0')>Ocultar nome do atendente</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Quando oculto, a mensagem enviada mostra apenas o departamento. Se usar o padrao, vale a configuracao do setor atual.
                </div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Horario do atendente</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Esse horario sera usado para decidir se notificacoes por transferencia podem ser enviadas para este atendente.
                </div>
            </div>

            <div class="col-12">
                @foreach($weekDays as $day => $label)
                    @php
                        $row = $businessHours[$day] ?? ['is_unavailable' => false, 'intervals' => []];
                        $intervals = old("business_hours.$day.intervals", $row['intervals']);
                        if (empty($intervals)) {
                            $intervals = [['starts_at' => null, 'ends_at' => null]];
                        }
                    @endphp
                    <div class="erpro-card" style="padding:16px;margin-bottom:12px;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                            <div>
                                <strong style="display:block;font-size:15px;">{{ $label }}</strong>
                                <div style="font-size:12px;color:#6b7280;">Voce pode definir mais de um periodo no mesmo dia.</div>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;">
                                <input type="hidden" name="business_hours[{{ $day }}][is_unavailable]" value="0">
                                <label style="display:flex;align-items:center;gap:8px;font-size:14px;">
                                    <input type="checkbox" class="js-user-day-unavailable-toggle" name="business_hours[{{ $day }}][is_unavailable]" value="1" @checked(old("business_hours.$day.is_unavailable", $row['is_unavailable'] ? '1' : '0') === '1')>
                                    <span>Indisponivel neste dia</span>
                                </label>
                            </div>
                        </div>

                        <div class="js-user-day-intervals" data-day="{{ $day }}" style="margin-top:12px;">
                            @foreach($intervals as $index => $interval)
                                <div class="js-user-interval-row" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;">
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Inicio</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][starts_at]" class="form-control-erpro" value="{{ $interval['starts_at'] ?? null }}">
                                    </div>
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Fim</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][ends_at]" class="form-control-erpro" value="{{ $interval['ends_at'] ?? null }}">
                                    </div>
                                    <button type="button" class="btn-outline-erpro js-user-remove-interval" style="padding:9px 12px;">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            @endforeach
                        </div>

                        <button type="button" class="btn-outline-erpro js-user-add-interval" data-day="{{ $day }}" style="margin-top:4px;">
                            <i class="bi bi-plus-lg"></i> Adicionar intervalo
                        </button>
                    </div>
                @endforeach
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Departamentos e hierarquia</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Defina onde esse usuario atua. Quanto menor o nivel hierarquico, maior a prioridade na estrutura interna do departamento.
                </div>
            </div>

            <div class="col-12 table-responsive-erpro">
                <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="25">
                    <thead>
                        <tr>
                            <th style="min-width:240px;">Departamento</th>
                            <th style="min-width:160px;">Papel no departamento</th>
                            <th style="min-width:180px;">Cargo / titulo</th>
                            <th style="min-width:140px;">Nivel hierarquico</th>
                            <th class="no-sort" style="min-width:220px;">Pode ver historico de subordinados</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($departments as $department)
                            @php
                                $existingMembership = $memberships[$department->id] ?? null;
                                $oldMembership = old("memberships.{$department->id}", []);
                                $enabled = old(
                                    "memberships.{$department->id}.enabled",
                                    $existingMembership ? '1' : '0'
                                ) === '1';
                                $departmentRole = old(
                                    "memberships.{$department->id}.role",
                                    $existingMembership?->pivot?->role ?? \App\Models\User::ROLE_ATTENDANT
                                );
                                $jobTitle = old(
                                    "memberships.{$department->id}.job_title",
                                    $existingMembership?->pivot?->job_title
                                );
                                $hierarchyLevel = old(
                                    "memberships.{$department->id}.hierarchy_level",
                                    $existingMembership?->pivot?->hierarchy_level ?? 100
                                );
                                $canViewDescendants = old(
                                    "memberships.{$department->id}.can_view_descendant_histories",
                                    $existingMembership?->pivot?->can_view_descendant_histories ? '1' : '0'
                                ) === '1';
                                unset($oldMembership);
                            @endphp
                            <tr>
                                <td>
                                    <input type="hidden" name="memberships[{{ $department->id }}][enabled]" value="0">
                                    <label style="display:flex;align-items:flex-start;gap:10px;">
                                        <input type="checkbox" name="memberships[{{ $department->id }}][enabled]" value="1" @checked($enabled)>
                                        <span>
                                            <strong>{{ $department->name }}</strong>
                                            <div style="font-size:12px;color:#6b7280;">
                                                {{ $department->hierarchy_name ?: 'Sem area definida' }}
                                                @if($department->parentDepartment)
                                                    | responde a {{ $department->parentDepartment->name }}
                                                @endif
                                            </div>
                                        </span>
                                    </label>
                                </td>
                                <td>
                                    <select name="memberships[{{ $department->id }}][role]" class="form-control-erpro">
                                        @foreach([
                                            'manager' => 'Gestor do departamento',
                                            'responsible' => 'Responsavel',
                                            'attendant' => 'Atendente',
                                            'viewer' => 'Visualizador',
                                        ] as $value => $label)
                                            <option value="{{ $value }}" @selected($departmentRole === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    <input type="text" name="memberships[{{ $department->id }}][job_title]" class="form-control-erpro" value="{{ $jobTitle }}" placeholder="Ex.: Coordenador, Analista, Diretor">
                                </td>
                                <td>
                                    <input type="number" min="1" max="999" name="memberships[{{ $department->id }}][hierarchy_level]" class="form-control-erpro" value="{{ $hierarchyLevel }}">
                                </td>
                                <td>
                                    <input type="hidden" name="memberships[{{ $department->id }}][can_view_descendant_histories]" value="0">
                                    <label style="display:flex;align-items:center;gap:8px;font-size:14px;">
                                        <input type="checkbox" name="memberships[{{ $department->id }}][can_view_descendant_histories]" value="1" @checked($canViewDescendants)>
                                        <span>Sim, pode acompanhar historicos dos departamentos abaixo.</span>
                                    </label>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" style="text-align:center;color:#9ca3af;">Cadastre pelo menos um departamento antes de vincular atendentes.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.attendants.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
    function bindUserIntervalActions() {
        document.querySelectorAll('.js-user-add-interval').forEach((button) => {
            button.addEventListener('click', function () {
                const day = this.dataset.day;
                const container = document.querySelector(`.js-user-day-intervals[data-day="${day}"]`);
                if (!container) return;

                const index = container.querySelectorAll('.js-user-interval-row').length;
                const wrapper = document.createElement('div');
                wrapper.className = 'js-user-interval-row';
                wrapper.style.cssText = 'display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;';
                wrapper.innerHTML = `
                    <div style="min-width:180px;flex:1 1 180px;">
                        <label class="form-label-erpro">Inicio</label>
                        <input type="time" name="business_hours[${day}][intervals][${index}][starts_at]" class="form-control-erpro">
                    </div>
                    <div style="min-width:180px;flex:1 1 180px;">
                        <label class="form-label-erpro">Fim</label>
                        <input type="time" name="business_hours[${day}][intervals][${index}][ends_at]" class="form-control-erpro">
                    </div>
                    <button type="button" class="btn-outline-erpro js-user-remove-interval" style="padding:9px 12px;">
                        <i class="bi bi-trash"></i>
                    </button>
                `;
                container.appendChild(wrapper);
                bindUserRemoveButtons(wrapper);
            });
        });

        document.querySelectorAll('.js-user-day-unavailable-toggle').forEach((toggle) => {
            const dayCard = toggle.closest('.erpro-card');
            const intervals = dayCard?.querySelector('.js-user-day-intervals');
            const addButton = dayCard?.querySelector('.js-user-add-interval');

            const refresh = () => {
                const disabled = toggle.checked;
                intervals?.querySelectorAll('input[type="time"]').forEach((input) => input.disabled = disabled);
                if (addButton) addButton.disabled = disabled;
            };

            toggle.addEventListener('change', refresh);
            refresh();
        });
    }

    function bindUserRemoveButtons(scope = document) {
        scope.querySelectorAll('.js-user-remove-interval').forEach((button) => {
            if (button.dataset.bound === '1') return;
            button.dataset.bound = '1';

            button.addEventListener('click', function () {
                const container = this.closest('.js-user-day-intervals');
                const row = this.closest('.js-user-interval-row');
                if (!container || !row) return;

                if (container.querySelectorAll('.js-user-interval-row').length === 1) {
                    row.querySelectorAll('input').forEach((input) => input.value = '');
                    return;
                }

                row.remove();
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindUserIntervalActions();
        bindUserRemoveButtons();
    });
</script>
@endpush
