@extends('layouts.platform')
@section('title', 'Diagnóstico e registros')
@section('description', 'Indicadores operacionais seguros para acompanhar o piloto e localizar falhas sem expor mensagens ou credenciais.')
@section('content')
@php
    $statusLabels = ['operational' => 'Operacional', 'attention' => 'Requer atenção', 'critical' => 'Indisponível'];
    $statusClasses = ['operational' => '', 'attention' => 'warn', 'critical' => 'danger'];
    $checkLabels = ['database' => 'Banco de dados', 'cache' => 'Cache', 'storage' => 'Arquivos', 'queue' => 'RabbitMQ', 'event_queue' => 'Fila de eventos', 'event_worker' => 'Worker de eventos', 'automation_worker' => 'Worker de automações', 'background_worker' => 'Worker geral', 'payment_worker' => 'Worker de pagamentos', 'transcription_worker' => 'Worker de transcrições', 'realtime_worker' => 'Worker em tempo real', 'scheduler' => 'Agendador', 'reverb' => 'Reverb'];
    $providerLabels = ['evolution_go' => 'Evolution', 'whatsapp_cloud_api' => 'Meta Cloud API'];
    $onboardingLabels = ['not_started' => 'Não iniciado', 'in_progress' => 'Em andamento', 'completed' => 'Concluído', 'blocked' => 'Bloqueado', 'error' => 'Erro'];
@endphp

<form class="toolbar" method="GET" action="{{ route('platform.operations') }}">
    <button type="submit">Consultar agora</button>
    <span class="muted">A consulta é somente leitura e não reenvia mensagens ou jobs.</span>
</form>

<section class="panel operation-summary">
    <div>
        <span class="eyebrow">Estado geral</span>
        <h2><span class="badge {{ $statusClasses[$overallStatus] }}">{{ $statusLabels[$overallStatus] }}</span></h2>
        <p>Capturado em {{ now()->format('d/m/Y H:i:s') }} · release {{ $release['release'] }} · {{ $release['environment'] }}</p>
    </div>
    <dl class="facts">
        <div><dt>Infraestrutura</dt><dd>{{ $summary['readiness'] ? 'Pronta' : 'Com falha' }}</dd></div>
        <div><dt>Ocorrências de mensagens</dt><dd>{{ $summary['messaging_attention'] }}</dd></div>
        <div><dt>Jobs com falha</dt><dd>{{ $summary['failed_jobs'] }}</dd></div>
        <div><dt>E-mail transacional</dt><dd>{{ $summary['email_configured'] ? 'Configurado' : 'Não configurado' }}</dd></div>
    </dl>
</section>

<section class="panel"><h2>Serviços essenciais</h2><div class="readiness">
    @foreach($readiness['checks'] as $name => $check)
        <span @class(['ready' => $check['status'] === 'ok', 'failed' => $check['status'] !== 'ok'])>{{ $checkLabels[$name] ?? $name }} · {{ $check['status'] === 'ok' ? 'OK' : 'Falha' }} · {{ $check['latency_ms'] }} ms</span>
    @endforeach
</div></section>

<div class="cards">
    <div class="card"><span>Eventos com falha</span><strong>{{ $messaging['failed_events'] }}</strong><small>{{ $messaging['blocked_events'] }} eventos posteriores bloqueados</small></div>
    <div class="card"><span>Envios incertos</span><strong>{{ $messaging['uncertain_messages'] }}</strong><small>Exigem conferência no provider</small></div>
    <div class="card"><span>Mensagens paradas</span><strong>{{ $messaging['stale_sending'] + $messaging['stale_pending'] }}</strong><small>Enviando ou pendentes além do limite</small></div>
    <div class="card"><span>Canais ativos</span><strong>{{ $summary['channels_connected'] }}</strong><small>{{ $summary['channels_attention'] }} requerem atenção</small></div>
</div>

<div class="split">
    <section class="panel"><h2>Canais</h2><div class="table-scroll"><table><thead><tr><th>Provider</th><th>Estado</th><th>Total</th></tr></thead><tbody>@forelse($channelStatuses as $item)<tr><td>{{ $providerLabels[$item->provider] ?? $item->provider }}</td><td><span @class(['badge', 'warn' => $item->status !== 'connected'])>{{ $item->status }}</span></td><td>{{ $item->total }}</td></tr>@empty<tr><td colspan="3" class="empty">Nenhum canal ativo.</td></tr>@endforelse</tbody></table></div></section>
    <section class="panel"><h2>Ativação dos clientes</h2><dl class="facts"><div><dt>Licenças válidas</dt><dd>{{ $licenses['valid'] }} / {{ $licenses['total'] }}</dd></div><div><dt>Licenças com última validação falha</dt><dd>{{ $licenses['failed'] }}</dd></div></dl><div class="tag-list">@forelse($onboardingStatuses as $item)<span class="badge {{ in_array($item->status, ['blocked', 'error'], true) ? 'warn' : '' }}">{{ $onboardingLabels[$item->status] ?? $item->status }}: {{ $item->total }}</span>@empty<span class="muted">Nenhum onboarding registrado.</span>@endforelse</div></section>
</div>

<section class="panel"><h2>Envios que exigem conferência</h2><p class="field-hint">A tela não permite reenvio automático. Confirme primeiro no provider para evitar mensagem duplicada.</p><div class="table-scroll"><table><thead><tr><th>Mensagem</th><th>Empresa</th><th>Conversa</th><th>Provider</th><th>Estado</th><th>Atualizada</th></tr></thead><tbody>@forelse($uncertainMessages as $message)<tr><td>#{{ $message->id }}</td><td>{{ $message->organization?->name ?? 'Empresa removida' }}</td><td>#{{ $message->conversation_id }}</td><td>{{ $providerLabels[$message->whatsappInstance?->provider] ?? ($message->whatsappInstance?->provider ?: 'Não identificado') }}</td><td><span class="badge warn">{{ $message->status }}</span></td><td>{{ $message->updated_at->format('d/m/Y H:i') }}</td></tr>@empty<tr><td colspan="6" class="empty">Nenhum envio incerto.</td></tr>@endforelse</tbody></table></div></section>

<section class="panel"><h2>Eventos com falha</h2><div class="table-scroll"><table><thead><tr><th>Evento</th><th>Empresa</th><th>Conversa</th><th>Tipo</th><th>Atualizado</th></tr></thead><tbody>@forelse($failedEvents as $event)<tr><td>#{{ $event->id }}</td><td>{{ $event->organization?->name ?? 'Empresa removida' }}</td><td>{{ $event->conversation_id ? '#'.$event->conversation_id : '—' }}</td><td>{{ $event->type }}</td><td>{{ $event->updated_at->format('d/m/Y H:i') }}</td></tr>@empty<tr><td colspan="5" class="empty">Nenhum evento com falha.</td></tr>@endforelse</tbody></table></div></section>

<section class="panel"><h2>Jobs com falha</h2><p class="field-hint">Somente nome, fila e horário são exibidos. Payloads, exceções e credenciais permanecem ocultos.</p><div class="table-scroll"><table><thead><tr><th>Referência</th><th>Fila</th><th>Job</th><th>Falhou em</th></tr></thead><tbody>@forelse($failedJobs as $job)<tr><td>{{ $job['uuid'] }}</td><td>{{ $job['queue'] }}</td><td>{{ $job['job'] }}</td><td>{{ \Illuminate\Support\Carbon::parse($job['failed_at'])->format('d/m/Y H:i') }}</td></tr>@empty<tr><td colspan="4" class="empty">Nenhum job com falha.</td></tr>@endforelse</tbody></table></div></section>
@endsection
