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

<div class="erpro-card mb-3"><a href="{{ route('settings.notifications.edit') }}" class="btn-outline-erpro"><i class="bi bi-bell"></i> Configurações de notificações</a></div>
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
                @include('settings.partials.business-hours-editor', [
                    'editorId' => 'profile-business-hours',
                    'closedKey' => 'is_unavailable',
                    'startKey' => 'starts_at',
                    'endKey' => 'ends_at',
                    'closedLabel' => 'Indisponivel',
                ])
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
