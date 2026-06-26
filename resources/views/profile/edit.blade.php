@extends('layouts.painel')
@section('title', 'Meu Perfil')

@section('content')
<div class="page-header">
    <div>
        <h1>Meu perfil</h1>
        <p>Atualize seus dados de acesso, WhatsApp para notificacoes e seus horarios de atendimento.</p>
    </div>
    <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form id="profileSettingsForm" method="POST" action="{{ route('profile.update') }}">
        @csrf
        @method('PUT')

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
                <input type="text" name="phone" class="form-control-erpro" value="{{ old('phone', $user->phone) }}" placeholder="Ex.: 5511999999999">
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Nova senha</label>
                <input type="password" name="password" class="form-control-erpro" autocomplete="new-password">
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Confirmar nova senha</label>
                <input type="password" name="password_confirmation" class="form-control-erpro" autocomplete="new-password">
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Preferencias da experiencia</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Controle o comportamento dos guias interativos exibidos na plataforma.
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label-erpro">Tutoriais guiados</label>
                <select name="tutorials_enabled" class="form-control-erpro">
                    <option value="1" @selected((string) old('tutorials_enabled', (int) ($user->tutorials_enabled ?? true)) === '1')>Ativados</option>
                    <option value="0" @selected((string) old('tutorials_enabled', (int) ($user->tutorials_enabled ?? true)) === '0')>Desativados</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Quando desativado, o sistema nao exibe o botao flutuante nem abre os tutoriais automaticamente.
                </div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Horarios de atendimento</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Esses horarios sao usados para disponibilidade operacional e para notificacoes por transferencia.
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
                                <div style="font-size:12px;color:#6b7280;">Voce pode informar mais de um intervalo no mesmo dia.</div>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;">
                                <input type="hidden" name="business_hours[{{ $day }}][is_unavailable]" value="0">
                                <label style="display:flex;align-items:center;gap:8px;font-size:14px;">
                                    <input type="checkbox" class="js-profile-day-unavailable-toggle" name="business_hours[{{ $day }}][is_unavailable]" value="1" @checked(old("business_hours.$day.is_unavailable", $row['is_unavailable'] ? '1' : '0') === '1')>
                                    <span>Indisponivel neste dia</span>
                                </label>
                            </div>
                        </div>

                        <div class="js-profile-day-intervals" data-day="{{ $day }}" style="margin-top:12px;">
                            @foreach($intervals as $index => $interval)
                                <div class="js-profile-interval-row" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;">
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Inicio</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][starts_at]" class="form-control-erpro" value="{{ $interval['starts_at'] ?? null }}">
                                    </div>
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Fim</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][ends_at]" class="form-control-erpro" value="{{ $interval['ends_at'] ?? null }}">
                                    </div>
                                    <button type="button" class="btn-outline-erpro js-profile-remove-interval" style="padding:9px 12px;">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            @endforeach
                        </div>

                        <button type="button" class="btn-outline-erpro js-profile-add-interval" data-day="{{ $day }}" style="margin-top:4px;">
                            <i class="bi bi-plus-lg"></i> Adicionar intervalo
                        </button>
                    </div>
                @endforeach
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar perfil
            </button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
    function bindProfileIntervalActions() {
        document.querySelectorAll('.js-profile-add-interval').forEach((button) => {
            button.addEventListener('click', function () {
                const day = this.dataset.day;
                const container = document.querySelector(`.js-profile-day-intervals[data-day="${day}"]`);
                if (!container) return;

                const index = container.querySelectorAll('.js-profile-interval-row').length;
                const wrapper = document.createElement('div');
                wrapper.className = 'js-profile-interval-row';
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
                    <button type="button" class="btn-outline-erpro js-profile-remove-interval" style="padding:9px 12px;">
                        <i class="bi bi-trash"></i>
                    </button>
                `;
                container.appendChild(wrapper);
                bindProfileRemoveButtons(wrapper);
            });
        });

        document.querySelectorAll('.js-profile-day-unavailable-toggle').forEach((toggle) => {
            const dayCard = toggle.closest('.erpro-card');
            const intervals = dayCard?.querySelector('.js-profile-day-intervals');
            const addButton = dayCard?.querySelector('.js-profile-add-interval');

            const refresh = () => {
                const disabled = toggle.checked;
                intervals?.querySelectorAll('input[type="time"]').forEach((input) => input.disabled = disabled);
                if (addButton) addButton.disabled = disabled;
            };

            toggle.addEventListener('change', refresh);
            refresh();
        });
    }

    function bindProfileRemoveButtons(scope = document) {
        scope.querySelectorAll('.js-profile-remove-interval').forEach((button) => {
            if (button.dataset.bound === '1') return;
            button.dataset.bound = '1';

            button.addEventListener('click', function () {
                const container = this.closest('.js-profile-day-intervals');
                const row = this.closest('.js-profile-interval-row');
                if (!container || !row) return;

                if (container.querySelectorAll('.js-profile-interval-row').length === 1) {
                    row.querySelectorAll('input').forEach((input) => input.value = '');
                    return;
                }

                row.remove();
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindProfileIntervalActions();
        bindProfileRemoveButtons();
    });
</script>
@endpush
