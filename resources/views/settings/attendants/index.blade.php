@extends('layouts.painel')
@section('title', 'Equipe e acessos')

@section('content')
<div class="page-header">
    <div>
        <h1>Equipe e acessos</h1>
        <p>Cadastre usuarios da operacao e ajuste a hierarquia deles por departamento.</p>
    </div>
    <a href="{{ route('settings.attendants.create') }}" class="btn-primary-erpro">
        <i class="bi bi-person-plus"></i> Novo atendente
    </a>
</div>

<div class="erpro-card table-responsive-erpro ft-desktop-records">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
        <thead>
            <tr>
                <th style="min-width:240px;">Nome</th>
                <th style="min-width:140px;">Perfil</th>
                <th style="min-width:360px;">Departamentos</th>
                <th style="min-width:110px;">Status</th>
                <th class="no-sort" style="width:120px;">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($users as $item)
                <tr>
                    <td>
                        <strong>{{ $item->name }}</strong>
                        <div style="font-size:12px;color:#6b7280;">{{ $item->email }}</div>
                    </td>
                    <td>{{ \App\Models\User::roleLabel($item->role) }}</td>
                    <td>
                        @forelse($item->departments as $department)
                            <div style="font-size:12px;margin-bottom:4px;">
                                {{ $department->name }} - {{ \App\Models\User::roleLabel($department->pivot->role) }}
                                @if($department->pivot->job_title)
                                    - {{ $department->pivot->job_title }}
                                @endif
                                - nivel {{ $department->pivot->hierarchy_level }}
                            </div>
                        @empty
                            <span style="color:#9ca3af;">Sem departamentos</span>
                        @endforelse
                    </td>
                    <td>{{ $item->is_active ? 'Ativo' : 'Inativo' }}</td>
                    <td>
                        <a href="{{ route('settings.attendants.edit', $item) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                            <i class="bi bi-pencil"></i> Editar
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" style="text-align:center;color:#9ca3af;">Nenhum atendente cadastrado.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="ft-mobile-records" aria-label="Equipe e acessos">
    @forelse($users as $item)
        <x-mobile-record-card :title="$item->name" :subtitle="$item->email" :status="$item->is_active ? 'Ativo' : 'Inativo'">
            <p><strong>Perfil:</strong> {{ \App\Models\User::roleLabel($item->role) }}</p>
            <p><strong>Departamentos:</strong> {{ $item->departments->pluck('name')->join(', ') ?: 'Nenhum' }}</p>
            <a class="btn-outline-erpro" href="{{ route('settings.attendants.edit', $item) }}">Editar atendente</a>
        </x-mobile-record-card>
    @empty
        <div class="ft-empty-state"><strong>Nenhum atendente cadastrado</strong></div>
    @endforelse
</div>
@endsection
