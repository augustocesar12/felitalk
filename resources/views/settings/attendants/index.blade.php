@extends('layouts.painel')
@section('title', 'Atendentes')

@section('content')
<div class="page-header">
    <div>
        <h1>Atendentes</h1>
        <p>Cadastre usuarios da operacao e ajuste a hierarquia deles por departamento.</p>
    </div>
    <a href="{{ route('settings.attendants.create') }}" class="btn-primary-erpro">
        <i class="bi bi-person-plus"></i> Novo atendente
    </a>
</div>

<div class="erpro-card table-responsive-erpro">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="10" style="min-width:1080px;">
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
@endsection
