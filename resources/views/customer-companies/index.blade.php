@extends('layouts.painel')
@section('title', 'Empresas clientes')

@section('content')
<div class="page-header">
    <div><h1>Empresas clientes</h1><p>Selecione uma empresa para abrir sua visão 360 de contatos, conversas e documentos.</p></div>
    @if($canCreate)<a href="{{ route('customer-companies.create') }}" class="btn-primary-erpro"><i class="bi bi-building-add"></i> Nova empresa</a>@endif
</div>

<div class="erpro-card" style="margin-bottom:16px;">
    <form method="GET" class="row g-3">
        <div class="col-md-5"><label class="form-label-erpro">Busca</label><input name="search" value="{{ $search }}" class="form-control-erpro" placeholder="Razão social, fantasia, documento ou contato"></div>
        <div class="col-md-2"><label class="form-label-erpro">Status</label><select name="status" class="form-control-erpro"><option value="">Todos</option>@foreach($statusOptions as $value => $label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label-erpro">Departamento</label><select name="department_id" class="form-control-erpro"><option value="">Todos</option>@foreach($departments as $department)<option value="{{ $department->id }}" @selected((int) request('department_id') === $department->id)>{{ $department->name }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label-erpro">Responsável</label><select name="responsible_user_id" class="form-control-erpro"><option value="">Todos</option>@foreach($users as $user)<option value="{{ $user->id }}" @selected((int) request('responsible_user_id') === $user->id)>{{ $user->name }}</option>@endforeach</select></div>
        <div class="col-md-1" style="display:flex;align-items:end;"><button class="btn-primary-erpro" type="submit">Filtrar</button></div>
    </form>
</div>

<div class="erpro-card table-responsive-erpro">
    <table class="table-erpro"><thead><tr><th>Empresa</th><th>Documento</th><th>Responsável</th><th>Departamento</th><th>Relacionamentos</th><th>Status</th><th></th></tr></thead>
        <tbody>@forelse($companies as $company)<tr>
            <td><a href="{{ route('customer-companies.show', $company) }}"><strong>{{ $company->displayName() }}</strong></a>@if($company->trade_name)<div style="font-size:12px;color:#6b7280;">{{ $company->legal_name }}</div>@endif</td>
            <td>{{ $company->tax_id ?: '—' }}</td><td>{{ $company->responsibleUser?->name ?? '—' }}</td><td>{{ $company->department?->name ?? '—' }}</td>
            <td>{{ $company->contacts_count }} contatos · {{ $company->conversations_count }} conversas</td>
            <td><span class="badge-erpro {{ $company->status === 'active' ? 'badge-green' : 'badge-gray' }}">{{ $statusOptions[$company->status] ?? $company->status }}</span></td>
            <td><a class="btn-outline-erpro" href="{{ route('customer-companies.show', $company) }}">Abrir visão 360</a></td>
        </tr>@empty<tr><td colspan="7"><div class="ft-empty-state"><strong>Nenhuma empresa encontrada</strong><p>Cadastre a primeira empresa cliente ou ajuste os filtros.</p></div></td></tr>@endforelse</tbody>
    </table>
</div>
<div style="margin-top:16px;">{{ $companies->links() }}</div>
@endsection
