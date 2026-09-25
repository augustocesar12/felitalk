@extends('layouts.platform')
@section('title', 'Visão geral')
@section('description', 'Empresas, atendimento e saúde do motor de mensagens em um só lugar.')
@section('content')
<form class="toolbar" method="GET"><label for="days">Volume de mensagens nos últimos</label><select id="days" name="days"><option value="7" @selected($days===7)>7 dias</option><option value="30" @selected($days===30)>30 dias</option><option value="90" @selected($days===90)>90 dias</option></select><button type="submit">Atualizar</button><a class="button secondary" href="{{ route('platform.operations') }}">Consultar diagnóstico e registros</a></form>
<div class="cards">
    <div class="card"><span>Empresas</span><strong>{{ number_format($metrics['organizations'],0,',','.') }}</strong><small>{{ $metrics['active_organizations'] }} ativas</small></div>
    <div class="card"><span>Usuários ativos</span><strong>{{ $metrics['users'] }}</strong><small>Contas das empresas</small></div>
    <div class="card"><span>WhatsApps conectados</span><strong>{{ $metrics['connected'] }} <small>/ {{ $metrics['instances'] }}</small></strong><small>Status registrado no sistema</small></div>
    <div class="card"><span>Mensagens no período</span><strong>{{ number_format($metrics['messages'],0,',','.') }}</strong><small>{{ $metrics['failed_messages'] }} com falha registrada</small></div>
</div>
<section class="panel" id="accounts">
    <h2>Contas e e-mails de login</h2>
    <form class="toolbar" method="GET" action="{{ route('platform.dashboard') }}#accounts">
        <input type="hidden" name="days" value="{{ $days }}">
        <label for="account-search">Buscar conta</label>
        <input id="account-search" name="account_search" value="{{ $accountSearch }}" placeholder="Nome ou e-mail" maxlength="150">
        <button type="submit">Buscar</button>
        @if($accountSearch !== '')<a href="{{ route('platform.dashboard', ['days' => $days]) }}#accounts">Limpar busca</a>@endif
    </form>
    <div class="table-scroll">
        <table>
            <thead><tr><th>Nome</th><th>E-mail de login</th><th>Empresa</th><th>Perfil</th><th>Situação</th></tr></thead>
            <tbody>
                @forelse($accounts as $account)
                    <tr>
                        <td>{{ $account->name }}</td>
                        <td>{{ $account->email }}</td>
                        <td>@if($account->organization)<a href="{{ route('platform.organization', $account->organization_id) }}">{{ $account->organization->name }}</a>@else Sem empresa vinculada @endif</td>
                        <td>{{ $account->is_platform_admin ? 'Super admin' : $account->systemRoleLabel() }}</td>
                        <td><span class="badge {{ $account->is_active ? '' : 'warn' }}">{{ $account->is_active ? 'Ativa' : 'Inativa' }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty">Nenhuma conta encontrada.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination">
        @if($accounts->previousPageUrl())<a href="{{ $accounts->previousPageUrl() }}#accounts">← Anterior</a>@endif
        <span>{{ $accounts->total() }} contas · Página {{ $accounts->currentPage() }} / {{ $accounts->lastPage() }}</span>
        @if($accounts->nextPageUrl())<a href="{{ $accounts->nextPageUrl() }}#accounts">Próxima →</a>@endif
    </div>
</section>
<div class="split">
<section class="panel"><h2>Operação agora</h2><dl class="facts"><div><dt>Aguardando atendimento</dt><dd>{{ $metrics['waiting'] }}</dd></div><div><dt>Em atendimento</dt><dd>{{ $metrics['open'] }}</dd></div><div><dt>Eventos pendentes</dt><dd>{{ $metrics['pending_events'] }}</dd></div><div><dt>Eventos em processamento ou com falha</dt><dd>{{ $metrics['failed_events'] }}</dd></div><div><dt>Entregas externas com falha final</dt><dd>{{ $metrics['failed_deliveries'] }}</dd></div><div><dt>Jobs armazenados no banco</dt><dd>{{ $metrics['queue_jobs'] }}</dd></div></dl><p class="timestamp">Último evento concluído: {{ $metrics['last_event'] ? \Illuminate\Support\Carbon::parse($metrics['last_event'])->format('d/m/Y H:i:s') : 'Ainda não há registro' }}</p></section>
<section class="panel"><h2>Ambiente</h2><dl class="facts"><div><dt>Resposta do banco</dt><dd>{{ $system['database_ms'] }} ms</dd></div><div><dt>Espaço livre</dt><dd>{{ $system['free_disk_gb'] }} GB</dd></div><div><dt>Memória desta requisição PHP</dt><dd>{{ $system['php_memory_mb'] }} MB</dd></div><div><dt>PHP</dt><dd>{{ $system['php'] }}</dd></div></dl><p class="timestamp">Capturado em {{ now()->format('d/m/Y H:i:s') }}. Recarregue para atualizar.</p></section>
</div>
<section class="panel"><h2>Empresas com maior volume</h2><div class="table-scroll"><table><thead><tr><th>Empresa</th><th>Plano local</th><th>Mensagens no período</th><th></th></tr></thead><tbody>@forelse($topOrganizations as $organization)<tr><td>{{ $organization->name }}</td><td>{{ $organization->plan }}</td><td>{{ $organization->period_messages_count }}</td><td><a href="{{ route('platform.organization',$organization) }}">Ver operação →</a></td></tr>@empty<tr><td colspan="4" class="empty">Nenhuma empresa cadastrada.</td></tr>@endforelse</tbody></table></div></section>
<section class="panel"><h2>Eventos que merecem atenção</h2><div class="table-scroll"><table><thead><tr><th>ID</th><th>Empresa</th><th>Evento</th><th>Estado</th><th>Atualizado</th></tr></thead><tbody>@forelse($failures as $event)<tr><td>#{{ $event->id }}</td><td><a href="{{ route('platform.organization',$event->organization_id) }}">Empresa #{{ $event->organization_id }}</a></td><td>{{ $event->type }}</td><td><span class="badge warn">{{ $event->status }}</span></td><td>{{ $event->updated_at->format('d/m H:i') }}</td></tr>@empty<tr><td colspan="5" class="empty">Nenhum evento em processamento ou com falha.</td></tr>@endforelse</tbody></table></div></section>
@endsection
