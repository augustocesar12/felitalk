@extends('layouts.platform')
@section('title', 'Limpeza de atendimentos antigos')
@section('description', 'Prévia da limpeza de '.$organization->name)
@section('content')
<div class="toolbar"><a href="{{ route('platform.organization', $organization) }}">← Voltar para {{ $organization->name }}</a></div>
<section class="panel">
    <h2>Limpeza de atendimentos antigos</h2>
    <p><strong>Empresa:</strong> {{ $organization->name }} (#{{ $organization->id }})</p>
    <p><strong>Última mensagem até:</strong> {{ \Carbon\Carbon::parse($data['cutoff_date'])->format('d/m/Y') }} ({{ $organization->timezone ?: config('app.timezone') }})</p>
    <p><strong>Atendimentos elegíveis:</strong> {{ number_format($count, 0, ',', '.') }}</p>
    <p>Atendimentos sem mensagens usam a data de criação. Atendimentos com mensagem posterior ou envio pendente, em andamento ou com falha ficam fora. Cada execução processa até {{ \App\Services\Conversations\LegacyConversationCleanup::BATCH_SIZE }} atendimentos; gere outra prévia para continuar.</p>
    <p>O atendimento será encerrado e ocultado da central. Mensagens, eventos e histórico serão preservados. Nenhuma mensagem será enviada ao cliente.</p>
    @if($sample->isNotEmpty())
        <div class="table-scroll"><table><thead><tr><th>ID</th><th>Situação</th><th>Criado em</th><th>Última mensagem</th></tr></thead><tbody>
        @foreach($sample as $conversation)<tr><td>#{{ $conversation->id }}</td><td>{{ \App\Models\Conversation::statusLabel($conversation->status) }}</td><td>{{ $conversation->created_at?->timezone($organization->timezone ?: config('app.timezone'))->format('d/m/Y H:i') }}</td><td>{{ $conversation->last_message_at?->timezone($organization->timezone ?: config('app.timezone'))->format('d/m/Y H:i') ?? 'Sem mensagens' }}</td></tr>@endforeach
        </tbody></table></div>
    @endif
    @if($count > 0)
    <form method="POST" action="{{ route('platform.organizations.conversations.cleanup.execute', $organization) }}" class="stack-form" onsubmit="return confirm('Encerrar e ocultar até {{ min($count, \App\Services\Conversations\LegacyConversationCleanup::BATCH_SIZE) }} atendimentos de {{ $organization->name }}?')">
        @csrf
        <input type="hidden" name="cutoff_date" value="{{ $data['cutoff_date'] }}">
        <input type="hidden" name="expected_count" value="{{ $count }}">
        <label>Digite exatamente o nome da empresa: <strong>{{ $organization->name }}</strong><input name="organization_name" autocomplete="off" required></label>
        <label>Sua senha atual<input type="password" name="current_password" autocomplete="current-password" required></label>
        <button type="submit" class="danger-button">Encerrar e ocultar até {{ min($count, \App\Services\Conversations\LegacyConversationCleanup::BATCH_SIZE) }} atendimentos</button>
    </form>
    @endif
</section>
@endsection
