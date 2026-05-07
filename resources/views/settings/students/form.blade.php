@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Aluno' : 'Novo Aluno')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar aluno' : 'Novo aluno' }}</h1>
        <p>Cadastre alunos que podem ser vinculados a contatos e usados nos atendimentos.</p>
    </div>
    <a href="{{ route('settings.students.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form method="POST" action="{{ $isEdit ? route('settings.students.update', $student) : route('settings.students.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $student->name) }}" required>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Matricula</label>
                <input type="text" name="registration_code" class="form-control-erpro" value="{{ old('registration_code', $student->registration_code) }}" placeholder="Opcional">
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Tipo sugerido de contato</label>
                <select name="contact_type" class="form-control-erpro">
                    <option value="student" @selected(old('contact_type', $student->contact_type ?? 'student') === 'student')>Aluno</option>
                    <option value="candidate" @selected(old('contact_type', $student->contact_type ?? 'student') === 'candidate')>Candidato</option>
                    <option value="parent" @selected(old('contact_type', $student->contact_type ?? 'student') === 'parent')>Responsavel</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Telefone</label>
                <input type="text" name="phone" class="form-control-erpro" value="{{ old('phone', $student->phone) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" class="form-control-erpro" value="{{ old('email', $student->email) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Documento</label>
                <input type="text" name="document" class="form-control-erpro" value="{{ old('document', $student->document) }}">
            </div>
            <div class="col-md-8">
                <label class="form-label-erpro">Relacionamento sugerido</label>
                <select id="studentRelationshipSelect" name="relationship" class="form-control-erpro" data-tags="true" data-placeholder="Selecione ou digite...">
                    <option value="">Selecione ou digite...</option>
                    @foreach([
                        'student' => 'Aluno',
                        'candidato' => 'Candidato',
                        'aluno titular' => 'Aluno titular',
                        'responsavel' => 'Responsavel',
                        'mae' => 'Mae',
                        'pai' => 'Pai',
                        'guardiao' => 'Guardiao',
                        'responsavel financeiro' => 'Responsavel financeiro',
                    ] as $value => $label)
                        <option value="{{ $value }}" @selected(old('relationship', $student->relationship) === $value)>{{ $label }}</option>
                    @endforeach
                    @php($currentRelationship = old('relationship', $student->relationship))
                    @if($currentRelationship && ! in_array($currentRelationship, ['student', 'candidato', 'aluno titular', 'responsavel', 'mae', 'pai', 'guardiao', 'responsavel financeiro'], true))
                        <option value="{{ $currentRelationship }}" selected>{{ $currentRelationship }}</option>
                    @endif
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Ativo</label>
                <select name="is_active" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_active', (int) $student->is_active) === '1')>Sim</option>
                    <option value="0" @selected((string) old('is_active', (int) $student->is_active) === '0')>Nao</option>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Observacoes</label>
                <textarea name="notes" rows="4" class="form-control-erpro">{{ old('notes', $student->notes) }}</textarea>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.students.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        initializeErproSelect2(document);
    });
</script>
@endpush
