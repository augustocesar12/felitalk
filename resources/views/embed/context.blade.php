<aside class="atende-context" aria-label="Contexto do cliente">
    <header class="atende-context-header"><strong>Contexto do cliente</strong></header>
    <div class="atende-context-scroll">
        <div class="atende-profile"><span class="atende-avatar large tone-2">{{ $contactInitials }}</span><strong>{{ $displayName }}</strong><span>{{ $conversation->contact?->phone }}</span></div>
        <section class="atende-context-section">
            <div class="atende-section-title"><strong>Sistema de origem</strong></div>
            <div class="embed-source">{{ $embeddedGrant->identity->application->name }}</div>
            <dl class="atende-details">
                @forelse($embeddedGrant->context ?? [] as $field)
                    <div><dt>{{ $field['label'] }}</dt><dd>{{ $field['value'] }}</dd></div>
                @empty
                    <div><dt>Contexto</dt><dd>Nenhum dado adicional enviado.</dd></div>
                @endforelse
            </dl>
        </section>
        <section class="atende-context-section">
            <div class="atende-section-title"><strong>Atendimento</strong></div>
            <dl class="atende-details"><div><dt>Fila</dt><dd>{{ $conversation->currentDepartment?->name }}</dd></div><div><dt>Atendente</dt><dd>{{ auth()->user()->name }}</dd></div></dl>
            <div class="atende-action-grid mt-3">
                @if($canAssign)<form method="POST" action="{{ \App\Support\ConversationRoutes::url('conversations.assign', $conversation) }}">@csrf<button type="submit">Assumir</button></form>@endif
                @if($canTransfer)<button type="button" data-bs-toggle="modal" data-bs-target="#transferModal">Transferir</button>@endif
                @if($canClose)<form method="POST" action="{{ \App\Support\ConversationRoutes::url('conversations.close', $conversation) }}">@csrf<button class="danger" type="submit">Encerrar</button></form>@endif
                @if($canReopen)<form method="POST" action="{{ \App\Support\ConversationRoutes::url('conversations.reopen', $conversation) }}">@csrf<button type="submit">Reabrir</button></form>@endif
            </div>
        </section>
    </div>
</aside>
