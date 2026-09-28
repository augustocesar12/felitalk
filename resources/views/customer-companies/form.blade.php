@extends('layouts.painel')
@section('title', $isEdit ? 'Editar empresa cliente' : 'Nova empresa cliente')

@section('content')
<div class="page-header"><div><h1>{{ $isEdit ? 'Editar empresa cliente' : 'Nova empresa cliente' }}</h1><p>Cadastre o contexto empresarial sem substituir o contato individual.</p></div><a href="{{ $isEdit ? route('customer-companies.show', $company) : route('customer-companies.index') }}" class="btn-outline-erpro">Voltar</a></div>
<div class="erpro-card"><form method="POST" action="{{ $isEdit ? route('customer-companies.update', $company) : route('customer-companies.store') }}">@csrf @if($isEdit) @method('PUT') @endif
    @if($linkConversation)
        <input type="hidden" name="link_conversation_id" value="{{ $linkConversation->id }}">
        <div class="atende-summary-box" style="margin-bottom:18px;"><strong>Cadastro iniciado pelo atendimento</strong><span>Ao salvar, {{ $linkConversation->contact->name }} será vinculado e esta empresa será definida como contexto da conversa.</span></div>
    @endif
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label-erpro">Razão social</label><input name="legal_name" class="form-control-erpro" required maxlength="255" value="{{ old('legal_name', $company->legal_name) }}"></div>
        <div class="col-md-6"><label class="form-label-erpro">Nome fantasia</label><input name="trade_name" class="form-control-erpro" maxlength="255" value="{{ old('trade_name', $company->trade_name) }}"></div>
        <div class="col-md-3"><label class="form-label-erpro">Identificação fiscal</label><select name="tax_id_type" class="form-control-erpro">@foreach($taxIdTypeOptions as $value => $label)<option value="{{ $value }}" @selected(old('tax_id_type', $company->tax_id_type) === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-3"><label class="form-label-erpro">Documento fiscal</label><input name="tax_id" class="form-control-erpro" maxlength="80" value="{{ old('tax_id', $company->tax_id) }}" placeholder="CNPJ ou documento estrangeiro"><small>Para CNPJ, os dígitos verificadores são validados.</small></div>
        <div class="col-md-3"><label class="form-label-erpro">Status</label><select name="status" class="form-control-erpro">@foreach($statusOptions as $value => $label)<option value="{{ $value }}" @selected(old('status', $company->status) === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-3"><label class="form-label-erpro">Telefone</label><input name="phone" class="form-control-erpro" maxlength="50" value="{{ old('phone', $company->phone) }}"></div>
        <div class="col-md-4"><label class="form-label-erpro">E-mail</label><input type="email" name="email" class="form-control-erpro" value="{{ old('email', $company->email) }}"></div>
        <div class="col-md-4"><label class="form-label-erpro">Website</label><input type="url" name="website" class="form-control-erpro" value="{{ old('website', $company->website) }}" placeholder="https://"></div>
        <div class="col-md-4"><label class="form-label-erpro">Departamento responsável</label><select name="department_id" class="form-control-erpro"><option value="">Não definido</option>@foreach($departments as $department)<option value="{{ $department->id }}" @selected((int) old('department_id', $company->department_id) === $department->id)>{{ $department->name }}</option>@endforeach</select></div>
        <div class="col-md-6"><label class="form-label-erpro">Responsável interno</label><select name="responsible_user_id" class="form-control-erpro"><option value="">Não definido</option>@foreach($users as $user)<option value="{{ $user->id }}" @selected((int) old('responsible_user_id', $company->responsible_user_id) === $user->id)>{{ $user->name }}</option>@endforeach</select></div>
        @if($linkConversation)
            <div class="col-md-4"><label class="form-label-erpro">Papel do contato</label><input name="contact_role" class="form-control-erpro" maxlength="100" value="{{ old('contact_role') }}" placeholder="Ex.: Sócio"></div>
            <div class="col-md-4"><label class="form-label-erpro">Cargo</label><input name="contact_position" class="form-control-erpro" maxlength="150" value="{{ old('contact_position') }}" placeholder="Ex.: Responsável financeiro"></div>
            <div class="col-md-4" style="display:flex;align-items:end;"><label><input type="checkbox" name="contact_is_primary" value="1" @checked(old('contact_is_primary'))> Contato principal da empresa</label></div>
        @endif
        <div class="col-12"><label class="form-label-erpro">Observações</label><textarea name="notes" rows="5" class="form-control-erpro">{{ old('notes', $company->notes) }}</textarea></div>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;"><a href="{{ route('customer-companies.index') }}" class="btn-outline-erpro">Cancelar</a><button class="btn-primary-erpro">Salvar empresa</button></div>
</form></div>
@endsection
