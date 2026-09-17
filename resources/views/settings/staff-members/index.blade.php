@extends('layouts.painel')
@section('title', 'Pessoas Internas')

@section('content')
<div class="page-header">
    <div>
        <h1>Pessoas internas</h1>
        <p>Cadastre professores, colaboradores e outros perfis internos para validacao do atendimento interno.</p>
    </div>
    <a href="{{ route('settings.staff-members.create') }}" class="btn-primary-erpro">
        <i class="bi bi-person-plus"></i> Nova pessoa interna
    </a>
</div>

<div class="erpro-card table-responsive-erpro ft-desktop-records">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
        <thead>
            <tr>
                <th style="min-width:240px;">Pessoa</th>
                <th style="min-width:150px;">Tipo</th>
                <th style="min-width:150px;">Matricula</th>
                <th style="min-width:220px;">Setor / cargo</th>
                <th style="min-width:110px;">Status</th>
                <th class="no-sort" style="width:120px;">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($staffMembers as $staffMember)
                <tr>
                    <td>
                        <strong>{{ $staffMember->name }}</strong>
                        <div style="font-size:12px;color:#6b7280;">{{ $staffMember->phone ?: '-' }}</div>
                        @if($staffMember->email)
                            <div style="font-size:12px;color:#6b7280;">{{ $staffMember->email }}</div>
                        @endif
                    </td>
                    <td>{{ \App\Models\StaffMember::typeLabel($staffMember->staff_type) }}</td>
                    <td>{{ $staffMember->registration_code ?: '-' }}</td>
                    <td>
                        <div>{{ $staffMember->department_name ?: '-' }}</div>
                        @if($staffMember->job_title)
                            <div style="font-size:12px;color:#6b7280;">{{ $staffMember->job_title }}</div>
                        @endif
                    </td>
                    <td>{{ $staffMember->is_active ? 'Ativo' : 'Inativo' }}</td>
                    <td>
                        <a href="{{ route('settings.staff-members.edit', $staffMember) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                            <i class="bi bi-pencil"></i> Editar
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td style="text-align:center;color:#9ca3af;">Nenhuma pessoa interna cadastrada.</td>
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
<div class="ft-mobile-records" aria-label="Pessoas internas">
    @forelse($staffMembers as $staffMember)
        <x-mobile-record-card :title="$staffMember->name" :subtitle="$staffMember->phone" :status="$staffMember->is_active ? 'Ativo' : 'Inativo'">
            <p><strong>Tipo:</strong> {{ \App\Models\StaffMember::typeLabel($staffMember->staff_type) }}</p>
            <p><strong>Matrícula:</strong> {{ $staffMember->registration_code ?: '-' }}</p>
            <p><strong>Setor:</strong> {{ $staffMember->department_name ?: '-' }}</p>
            <a class="btn-outline-erpro" href="{{ route('settings.staff-members.edit', $staffMember) }}">Editar pessoa</a>
        </x-mobile-record-card>
    @empty
        <div class="ft-empty-state"><strong>Nenhuma pessoa interna cadastrada</strong></div>
    @endforelse
</div>
@endsection
