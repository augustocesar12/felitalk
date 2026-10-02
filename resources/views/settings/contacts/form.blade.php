@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Contato' : 'Novo Contato')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar contato' : 'Novo contato' }}</h1>
        <p>Cadastre pessoas e vincule-as às empresas atendidas pela operação.</p>
    </div>
    <a href="{{ route('settings.contacts.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form method="POST" action="{{ $isEdit ? route('settings.contacts.update', $contact) : route('settings.contacts.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $contact->name) }}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Telefone</label>
                <input type="text" name="phone" class="form-control-erpro" value="{{ old('phone', $contact->phone) }}" required>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Tipo</label>
                <select name="contact_type" class="form-control-erpro" required>
                    @if(! array_key_exists($contact->contact_type, $contactTypeOptions) && filled($contact->contact_type))
                        <option value="{{ $contact->contact_type }}" selected>Contato legado</option>
                    @endif
                    @foreach($contactTypeOptions as $value => $label)
                        <option value="{{ $value }}" @selected(old('contact_type', $contact->contact_type ?? 'candidate') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" class="form-control-erpro" value="{{ old('email', $contact->email) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Documento</label>
                <input type="text" name="document" class="form-control-erpro" value="{{ old('document', $contact->document) }}">
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">URL da foto</label>
                <input type="url" name="photo_url" class="form-control-erpro" value="{{ old('photo_url', $contact->photoUrl()) }}" placeholder="https://...">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Essa imagem sera exibida no atendimento quando houver um link publico valido.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Relacionamento</label>
                <input type="text" name="relationship" class="form-control-erpro" value="{{ old('relationship', $contact->relationship) }}" placeholder="Ex.: Cliente, sócio, financeiro, fornecedor">
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Status</label>
                <select name="is_active" class="form-control-erpro" required>
                    <option value="1" @selected((string) old('is_active', (int) ($contact->is_active ?? true)) === '1')>Ativo</option>
                    <option value="0" @selected((string) old('is_active', (int) ($contact->is_active ?? true)) === '0')>Inativo</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Tags existentes</label>
                <select name="tag_ids[]" class="form-control-erpro" multiple size="5">
                    @foreach($tags as $tag)
                        <option value="{{ $tag->id }}" @selected(collect(old('tag_ids', $contact->tags->pluck('id')->all() ?? []))->contains($tag->id))>{{ $tag->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Empresas vinculadas</label>
                @php
                    $selectedCompanyIds = collect(old(
                        'customer_company_ids',
                        $isEdit ? $contact->customerCompanies->pluck('id')->all() : $preselectedCompanyIds
                    ));
                @endphp
                <select name="customer_company_ids[]" class="form-control-erpro" multiple size="6">
                    @foreach($companies as $company)
                        <option value="{{ $company->id }}" @selected($selectedCompanyIds->contains($company->id))>
                            {{ $company->displayName() }}{{ $company->tax_id ? ' · '.$company->tax_id : '' }}
                        </option>
                    @endforeach
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Um contato pode pertencer a várias empresas. Função, cargo e contato principal podem ser detalhados na Empresa 360.
                </div>
            </div>

            @if($schoolEnabled)
            <div class="col-12">
                <hr style="margin:4px 0;">
            </div>

            <div class="col-md-6">
                <label class="form-label-erpro">Alunos vinculados</label>
                <select name="student_ids[]" id="contactStudentSelect" class="form-control-erpro" multiple size="6">
                    @foreach($students as $student)
                        <option
                            value="{{ $student->id }}"
                            data-prefill-name="{{ $student->name }}"
                            data-prefill-phone="{{ $student->phone }}"
                            data-prefill-email="{{ $student->email }}"
                            data-prefill-document="{{ $student->document }}"
                            data-prefill-type="{{ $student->contact_type ?: 'student' }}"
                            data-prefill-relationship="{{ $student->relationship ?: 'student' }}"
                            data-prefill-notes="{{ $student->notes }}"
                            @selected(collect(old('student_ids', $contact->students->pluck('id')->all() ?? []))->contains($student->id))
                        >{{ $student->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Turmas vinculadas</label>
                <select name="classroom_ids[]" class="form-control-erpro" multiple size="6">
                    @foreach($classrooms as $classroom)
                        <option value="{{ $classroom->id }}" @selected(collect(old('classroom_ids', $contact->classrooms->pluck('id')->all() ?? []))->contains($classroom->id))>{{ $classroom->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-6">
                <label class="form-label-erpro">Criar novos alunos</label>
                <textarea name="new_students" rows="4" class="form-control-erpro" placeholder="Um por linha ou separados por virgula">{{ old('new_students') }}</textarea>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Criar novas turmas</label>
                <textarea name="new_classrooms" rows="4" class="form-control-erpro" placeholder="Um por linha ou separados por virgula">{{ old('new_classrooms') }}</textarea>
            </div>
            @endif

            <div class="col-12">
                <label class="form-label-erpro">Criar novas tags</label>
                <textarea name="new_tags" rows="4" class="form-control-erpro" placeholder="Ex.: financeiro, rematricula, prioritario">{{ old('new_tags') }}</textarea>
            </div>

            <div class="col-12">
                <label class="form-label-erpro">Observacoes</label>
                <textarea name="notes" class="form-control-erpro" rows="4">{{ old('notes', $contact->notes) }}</textarea>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.contacts.index') }}" class="btn-outline-erpro">Cancelar</a>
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
        const studentSelect = document.getElementById('contactStudentSelect');
        if (!studentSelect) return;

        studentSelect.addEventListener('change', function () {
            const selectedOptions = Array.from(this.selectedOptions);
            if (selectedOptions.length !== 1) return;

            const option = selectedOptions[0];
            const mappings = [
                ['name', 'prefillName'],
                ['phone', 'prefillPhone'],
                ['email', 'prefillEmail'],
                ['document', 'prefillDocument'],
                ['relationship', 'prefillRelationship'],
                ['notes', 'prefillNotes'],
            ];

            mappings.forEach(([fieldName, datasetKey]) => {
                const field = document.querySelector(`[name="${fieldName}"]`);
                const value = option.dataset[datasetKey] || '';
                if (field && field.value.trim() === '' && value.trim() !== '') {
                    field.value = value;
                }
            });

            const typeField = document.querySelector('[name="contact_type"]');
            const suggestedType = option.dataset.prefillType || 'student';
            if (typeField && ['unknown', 'candidate', 'prospect'].includes(typeField.value) && suggestedType !== '') {
                typeField.value = suggestedType;
            }
        });
    });
</script>
@endpush
