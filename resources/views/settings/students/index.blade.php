@extends('layouts.painel')
@section('title', 'Alunos')

@section('content')
<div class="page-header">
    <div>
        <h1>Alunos</h1>
        <p>Cadastre alunos para relacionar contatos, turmas e atendimentos futuros.</p>
    </div>
    <a href="{{ route('settings.students.create') }}" class="btn-primary-erpro">
        <i class="bi bi-person-vcard"></i> Novo aluno
    </a>
</div>

<div class="erpro-card table-responsive-erpro ft-desktop-records">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
        <thead>
            <tr>
                <th style="min-width:260px;">Nome</th>
                <th style="min-width:180px;">Matricula</th>
                <th style="min-width:200px;">Contato sugerido</th>
                <th style="min-width:140px;">Contatos vinculados</th>
                <th style="min-width:110px;">Status</th>
                <th class="no-sort" style="width:120px;">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($students as $student)
                <tr>
                    <td><strong>{{ $student->name }}</strong></td>
                    <td>{{ $student->registration_code ?: '-' }}</td>
                    <td>
                        <div style="font-size:12px;">{{ $student->phone ?: '-' }}</div>
                        @if($student->email)
                            <div style="font-size:12px;color:#6b7280;">{{ $student->email }}</div>
                        @endif
                    </td>
                    <td>{{ $student->contacts_count }}</td>
                    <td>{{ $student->is_active ? 'Ativo' : 'Inativo' }}</td>
                    <td>
                        <a href="{{ route('settings.students.edit', $student) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                            <i class="bi bi-pencil"></i> Editar
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td style="text-align:center;color:#9ca3af;">Nenhum aluno cadastrado.</td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="ft-mobile-records" aria-label="Alunos">
    @forelse($students as $student)
        <article class="ft-mobile-record-card">
            <header><strong>{{ $student->name }}</strong><span class="ft-mobile-record-status">{{ $student->is_active ? 'Ativo' : 'Inativo' }}</span></header>
            <p>Matrícula: {{ $student->registration_code ?: 'Não informada' }}</p>
            <details><summary>Ver detalhes</summary><div class="ft-mobile-record-details">
                <p><strong>Telefone:</strong> {{ $student->phone ?: 'Não informado' }}</p>
                <p><strong>E-mail:</strong> {{ $student->email ?: 'Não informado' }}</p>
                <p><strong>Contatos vinculados:</strong> {{ $student->contacts_count }}</p>
                <a class="btn-outline-erpro" href="{{ route('settings.students.edit', $student) }}">Editar aluno</a>
            </div></details>
        </article>
    @empty <div class="ft-empty-state">Nenhum aluno cadastrado.</div> @endforelse
</div>
@endsection
