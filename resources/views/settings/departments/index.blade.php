@extends('layouts.painel')
@section('title', $scopedDepartmentEditorAccess ? 'Departamento' : 'Departamentos')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $scopedDepartmentEditorAccess ? 'Departamento' : 'Departamentos' }}</h1>
        <p>
            @if($scopedDepartmentEditorAccess)
                Edite parametros operacionais dos departamentos sob sua responsabilidade, como horarios, SLA, descricao e exibicao nos menus.
            @else
                Organize a estrutura entre departamentos e ajuste a hierarquia operacional.
            @endif
        </p>
    </div>
    @unless($scopedDepartmentEditorAccess)
        <a href="{{ route('settings.departments.create') }}" class="btn-primary-erpro">
            <i class="bi bi-plus-lg"></i> Novo departamento
        </a>
    @endunless
</div>

<div id="departmentsTableBlock" class="erpro-card table-responsive-erpro">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
        <thead>
            <tr>
                <th style="min-width:260px;">Nome</th>
                <th style="min-width:160px;">Hierarquia</th>
                <th style="min-width:180px;">Departamento pai</th>
                <th style="min-width:170px;">Entrada direta</th>
                <th style="min-width:90px;">Ordem</th>
                <th style="min-width:110px;">Status</th>
                <th class="no-sort" style="width:120px;">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($departments as $department)
                <tr>
                    <td>
                        <strong>{{ $department->name }}</strong>
                        @if($department->description)
                            <div style="font-size:12px;color:#6b7280;">{{ $department->description }}</div>
                        @endif
                    </td>
                    <td>{{ $department->hierarchy_name ?: '-' }}</td>
                    <td>{{ $department->parentDepartment?->name ?: '-' }}</td>
                    <td>{{ $department->is_public_entry ? 'Sim' : 'Nao' }}</td>
                    <td>{{ $department->sort_order }}</td>
                    <td>{{ $department->is_active ? 'Ativo' : 'Inativo' }}</td>
                    <td>
                        <a href="{{ route('settings.departments.edit', $department) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                            <i class="bi bi-pencil"></i> {{ $scopedDepartmentEditorAccess ? 'Editar parametros' : 'Editar' }}
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" style="text-align:center;color:#9ca3af;">
                        {{ $scopedDepartmentEditorAccess ? 'Nenhum departamento vinculado ao seu perfil.' : 'Nenhum departamento cadastrado.' }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
