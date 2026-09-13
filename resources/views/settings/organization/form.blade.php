@extends('layouts.painel')
@section('title', 'Organização e plano')

@section('content')
<div class="page-header">
    <span class="visually-hidden">Dados da empresa</span>
    <div>
        <h1>Organização e plano</h1>
        <p>Informações institucionais, plano contratado e recursos disponíveis para sua operação.</p>
    </div>
    <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="plan-overview-card">
    <div class="plan-overview-main">
        <div class="plan-overview-icon"><i class="bi bi-gem"></i></div>
        <div>
            <span>Plano contratado</span>
            <strong>{{ $organization->planLabel() }}</strong>
            <small>Os recursos abaixo controlam menu, acesso e disponibilidade dos modulos.</small>
        </div>
    </div>
    <div class="plan-feature-list">
        @foreach($enabledFeatureLabels as $feature => $label)
            <span class="plan-feature-pill {{ array_key_exists($feature, $addonLabels) ? 'is-addon' : ($organization->plan === 'pro' && in_array($feature, config('product.plans.pro.features', []), true) ? 'is-pro' : '') }}">
                @if(array_key_exists($feature, $addonLabels)) Add-on · @elseif($organization->plan === 'pro' && in_array($feature, config('product.plans.pro.features', []), true)) Pro · @endif{{ $label }}
            </span>
        @endforeach
    </div>
</div>

<div class="erpro-card">
    <form method="POST" action="{{ route('settings.organization.update') }}">
        @csrf
        @method('PUT')

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome da empresa</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $organization->name) }}" required>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado em variaveis como <code>/organizacao</code>.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Razao social</label>
                <input type="text" name="legal_name" class="form-control-erpro" value="{{ old('legal_name', $organization->legal_name) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Documento</label>
                <input type="text" name="document" class="form-control-erpro" value="{{ old('document', $organization->document) }}" placeholder="CNPJ, CPF ou identificador fiscal">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado em <code>/documento_organizacao</code>.
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">E-mail principal</label>
                <input type="email" name="email" class="form-control-erpro" value="{{ old('email', $organization->email) }}" placeholder="contato@empresa.com.br">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado em <code>/email_organizacao</code>.
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Telefone principal</label>
                <input type="text" name="phone" class="form-control-erpro" value="{{ old('phone', $organization->phone) }}" placeholder="5511999999999">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado em <code>/telefone_organizacao</code>.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Site</label>
                <input type="url" name="website" class="form-control-erpro" value="{{ old('website', $organizationSettings['website'] ?? '') }}" placeholder="https://empresa.com.br">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado em <code>/site</code>.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Timezone</label>
                <input type="text" name="timezone" class="form-control-erpro" value="{{ old('timezone', $organization->timezone) }}" required placeholder="America/Sao_Paulo">
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Tutoriais guiados da plataforma</label>
                <select name="tutorials_enabled" class="form-control-erpro">
                    <option value="1" @selected((string) old('tutorials_enabled', (int) ($organizationSettings['tutorials_enabled'] ?? true)) === '1')>Ativados para a empresa</option>
                    <option value="0" @selected((string) old('tutorials_enabled', (int) ($organizationSettings['tutorials_enabled'] ?? true)) === '0')>Desativados para todos os usuarios</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Quando esta opcao estiver desligada, nenhum usuario da empresa vera os tutoriais, mesmo que tenha ativado no proprio perfil.
                </div>
            </div>
            <div class="col-12">
                <div style="padding:14px 16px;border:1px dashed #cbd5e1;border-radius:14px;background:#f8fafc;font-size:12px;color:#475569;">
                    Variaveis dinamicas desta tela: <code>/organizacao</code>, <code>/documento_organizacao</code>, <code>/telefone_organizacao</code>, <code>/email_organizacao</code> e <code>/site</code>.
                    Aliases legados continuam funcionando: <code>/escola</code>, <code>/cnpj</code>, <code>/telefone_escola</code> e <code>/email_escola</code>.
                </div>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>
@endsection
