@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Pessoa Interna' : 'Nova Pessoa Interna')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar pessoa interna' : 'Nova pessoa interna' }}</h1>
        <p>Esses cadastros podem ser usados para reconhecer e validar o atendimento interno por telefone ou matricula.</p>
    </div>
    <a href="{{ route('settings.staff-members.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form method="POST" action="{{ $isEdit ? route('settings.staff-members.update', $staffMember) : route('settings.staff-members.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $staffMember->name) }}" required>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Tipo</label>
                <select name="staff_type" class="form-control-erpro" required>
                    @foreach(\App\Models\StaffMember::typeOptions() as $value => $label)
                        <option value="{{ $value }}" @selected(old('staff_type', $staffMember->staff_type ?? 'employee') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Ativo</label>
                <select name="is_active" class="form-control-erpro" required>
                    <option value="1" @selected((string) old('is_active', (int) ($staffMember->is_active ?? true)) === '1')>Ativo</option>
                    <option value="0" @selected((string) old('is_active', (int) ($staffMember->is_active ?? true)) === '0')>Inativo</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Matricula / codigo interno</label>
                <input type="text" name="registration_code" class="form-control-erpro" value="{{ old('registration_code', $staffMember->registration_code) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Telefone</label>
                <input type="text" name="phone" class="form-control-erpro" value="{{ old('phone', $staffMember->phone) }}" placeholder="5511999999999">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" class="form-control-erpro" value="{{ old('email', $staffMember->email) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Documento</label>
                <input type="text" name="document" class="form-control-erpro" value="{{ old('document', $staffMember->document) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Setor de origem</label>
                <input type="text" name="department_name" class="form-control-erpro" value="{{ old('department_name', $staffMember->department_name) }}" placeholder="Ex.: Corpo docente, RH, TI">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Cargo / funcao</label>
                <input type="text" name="job_title" class="form-control-erpro" value="{{ old('job_title', $staffMember->job_title) }}" placeholder="Ex.: Professor, Analista, Coordenador">
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Observacoes</label>
                <textarea name="notes" rows="4" class="form-control-erpro">{{ old('notes', $staffMember->notes) }}</textarea>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.staff-members.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>
@endsection
