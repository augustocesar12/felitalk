@extends('layouts.painel')
@section('title', 'Assistente FeliTalk')
@section('content')
<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div><h1 class="h4 mb-1">Assistente FeliTalk</h1><p class="text-muted mb-0">{{ $configuration?->workspace_name ?? 'Configure sua operação' }}</p></div>
        <div class="d-flex gap-2">
            @if(Route::has('assistant.setup'))<a class="btn btn-outline-primary" href="{{ route('assistant.setup') }}">Configurar</a>@endif
            @if($configuration)<a class="btn btn-outline-primary" href="{{ route('assistant.history') }}">Histórico e importação</a><a class="btn btn-outline-secondary" href="{{ route('assistant.export') }}">Exportar CSV</a>@endif
        </div>
    </div>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @if(!$configuration)
        <div class="alert alert-info">Nenhuma operação configurada.</div>
    @else
        @unless($configuration->enabled)<div class="alert alert-warning">O assistente está desativado. O histórico permanece disponível.</div>@endunless
        <div class="row g-3 mb-3">
            @php($money = fn($cents) => 'R$ '.number_format($cents / 100, 2, ',', '.'))
            @foreach(['quantity'=>'Pizzas','orders'=>'Valor dos pedidos','reported'=>'Pagamentos informados','verified'=>'Recebimentos conferidos','receivable'=>'A receber','expenses'=>'Despesas','reimbursement'=>'Reembolsos pendentes','pending'=>'Registros pendentes'] as $key => $label)
                <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><p class="small text-muted mb-1">{{ $label }}</p><div class="h5 mb-0">{{ in_array($key, ['quantity','pending']) ? $summary[$key] : $money($summary[$key]) }}</div></div></div></div>
            @endforeach
        </div>
        @if($summary['unpriced_orders'])<div class="alert alert-warning">{{ $summary['unpriced_orders'] }} pedido(s) com preço pendente. Os valores financeiros exibidos são parciais.</div>@endif
        <details class="card mb-3"><div class="card-body">
            <summary class="h6">Catálogo e preços</summary>
            <p class="small text-muted">Informe o preço unitário em centavos e a data inicial de vigência. Preços anteriores à vigência permanecem pendentes. Para alterar um produto, envie o mesmo nome.</p>
            @foreach($catalog as $item)<p class="small mb-1">{{ $item->name }} · {{ $item->unit_price_cents === null ? 'Sem preço' : $money($item->unit_price_cents) }} · {{ $item->effective_from ?? 'Sem vigência' }} · {{ $item->is_active ? 'Ativo' : 'Inativo' }} · {{ implode(', ', json_decode($item->aliases ?? '[]', true) ?: []) }}</p>@endforeach
            <form method="post" action="{{ route('assistant.catalog') }}" class="row g-2 mt-2">
                @csrf
                <div class="col-md-3"><label class="form-label">Produto</label><input name="name" class="form-control" required maxlength="100"></div>
                <div class="col-md-3"><label class="form-label">Nomes alternativos separados por vírgula</label><input name="aliases" class="form-control"></div>
                <div class="col-md-2"><label class="form-label">Preço em centavos</label><input type="number" min="1" name="price_cents" class="form-control"></div>
                <div class="col-md-2"><label class="form-label">Vigente desde</label><input type="date" name="effective_from" class="form-control" value="{{ now()->toDateString() }}"></div>
                <div class="col-md-2"><label class="form-label">Ativo</label><select name="is_active" class="form-select"><option value="1">Sim</option><option value="0">Não</option></select></div>
                <div class="col-12"><button class="btn btn-outline-primary">Salvar produto</button></div>
            </form>
            <form method="post" action="{{ route('assistant.catalog.apply') }}" class="mt-2">@csrf
                <button class="btn btn-outline-secondary">Aplicar preços vigentes aos pedidos sem preço</button>
            </form>
        </div></details>
        @if($summary['rosters'])
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Listas de compras para conciliação</h2>
            <p class="text-muted small">Estas listas são informativas. As quantidades não são somadas aos pedidos. A correspondência usa o nome no mesmo grupo e operação.</p>
            @foreach($summary['rosters'] as $roster)
                <details class="border rounded p-2 mb-2">
                    <summary>Lista #{{ $roster['id'] }} · {{ $roster['total'] }} pizza(s) informada(s) @if($roster['stated_total'] !== null) · Total declarado {{ $roster['stated_total'] }} @endif</summary>
                    <table class="table table-sm mt-2"><thead><tr><th>Nome</th><th>Lista</th><th>Pedidos por nome</th></tr></thead><tbody>
                    @foreach($roster['entries'] as $entry)<tr><td>{{ $entry['subject'] }}</td><td>{{ $entry['quantity'] }}</td><td>{{ $entry['matched'] ?? 'Nome repetido' }}</td></tr>@endforeach
                    </tbody></table>
                </details>
            @endforeach
        </div></div>
        @endif
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Produção por sabor</h2>
            @forelse($summary['flavors'] as $flavor => $qty)
                <div class="d-flex justify-content-between py-1 border-bottom"><span>{{ $flavor }}</span><strong>{{ $qty }}</strong></div>
            @empty<p class="text-muted mb-0">Nenhum pedido registrado.</p>@endforelse
        </div></div>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Registros e conferências</h2>
            <form class="row g-2 mb-3" method="get" action="{{ route('assistant.index') }}">
                <div class="col-auto"><select class="form-select" name="state" aria-label="Estado"><option value="">Todos os estados</option>@foreach(['posted'=>'Registrado','pending'=>'Pendente','void'=>'Cancelado'] as $value=>$label)<option value="{{ $value }}" @selected(request('state')===$value)>{{ $label }}</option>@endforeach</select></div>
                <div class="col-auto"><select class="form-select" name="kind" aria-label="Tipo"><option value="">Todos os tipos</option>@foreach(['order'=>'Pedido','payment_reported'=>'Pagamento informado','payment_verified'=>'Pagamento conferido','expense'=>'Despesa','supplier_paid'=>'Fornecedor pago','reimbursement_paid'=>'Reembolsado','note'=>'Nota'] as $value=>$label)<option value="{{ $value }}" @selected(request('kind')===$value)>{{ $label }}</option>@endforeach</select></div>
                <div class="col-auto"><button class="btn btn-primary">Filtrar</button></div>
            </form>
            @forelse($records as $record)
                @php($candidate = $record->details['candidate'] ?? $record->details ?? [])
                <details class="border rounded p-3 mb-2">
                    <summary><strong>#{{ $record->id }} · {{ $record->subject ?? 'Sem identificação' }}</strong> <span class="text-muted">{{ $record->kind }} · {{ $record->state }}</span> {{ $record->amount_cents === null ? '' : $money($record->amount_cents) }}</summary>
                    <p class="small text-muted mt-2">Origem: mensagem #{{ $record->assistant_message_id }} · Referência: {{ $record->related_record_id ?? '—' }}</p>
                    @if(in_array($record->kind,['order','expense','payment_reported','note']) && $record->state !== 'void')
                        <form method="post" action="{{ route('assistant.review', $record->id) }}" class="row g-2 mt-2">
                            @csrf
                            <div class="col-md-4"><label class="form-label">Tipo</label><select class="form-select" name="kind">@foreach(['order'=>'Pedido','payment_reported'=>'Pagamento informado','expense'=>'Despesa'] as $val=>$lab)<option value="{{ $val }}" @selected($record->kind===$val)>{{ $lab }}</option>@endforeach</select></div>
                            <div class="col-md-4"><label class="form-label">Cliente ou fornecedor</label><input class="form-control" name="subject" value="{{ $candidate['subject'] ?? $record->subject }}" maxlength="150"></div>
                            <div class="col-md-4"><label class="form-label">Valor (centavos)</label><input class="form-control" name="amount_cents" type="number" min="1" value="{{ $candidate['amount_cents'] ?? $record->amount_cents }}"></div>
                            <div class="col-12"><label class="form-label">Itens do pedido: sabor|quantidade|preço em centavos</label><textarea class="form-control" name="items" rows="2">{{ collect($candidate['items'] ?? [])->filter(fn($item)=>is_array($item))->map(fn($item)=>($item['flavor'] ?? '').'|'.($item['quantity'] ?? '').'|'.($item['unit_price_cents'] ?? ''))->implode("\n") }}</textarea></div>
                            <div class="col-md-4"><label class="form-label">Pedido relacionado (ID)</label><input class="form-control" name="reference_id" type="number" min="1" value="{{ $candidate['reference_id'] ?? $record->related_record_id }}"></div>
                            <div class="col-md-4"><label class="form-label">Pagador da despesa</label><select class="form-select" name="payer"><option value="">Selecione</option>@foreach(['member'=>'Integrante','organization'=>'Organização','unpaid'=>'Não paga'] as $val=>$lab)<option value="{{ $val }}" @selected(($candidate['payer'] ?? null)===$val)>{{ $lab }}</option>@endforeach</select></div>
                            <div class="col-md-4"><label class="form-label">Integrante</label><input class="form-control" name="member" value="{{ $candidate['member'] ?? '' }}"></div>
                            <div class="col-12 form-check ms-2"><input name="supplier_paid" type="checkbox" class="form-check-input" value="1" @checked($candidate['supplier_paid'] ?? false)><label class="form-check-label">Fornecedor pago</label></div>
                            <div class="col-12"><label class="form-label">Motivo da revisão</label><input class="form-control" name="reason" required maxlength="500"></div>
                            <div class="col-12 d-flex gap-2 flex-wrap">
                                <button class="btn btn-primary" name="action" value="save">Salvar / conferir registro</button>
                                <button class="btn btn-outline-danger" name="action" value="void">Cancelar registro</button>
                                @if($record->state==='posted' && $record->kind==='payment_reported')<button class="btn btn-success" name="action" value="verify_payment">Confirmar recebimento</button>@endif
                                @if($record->state==='posted' && $record->kind==='expense')<button class="btn btn-outline-success" name="action" value="pay_supplier">Fornecedor pago</button><button class="btn btn-outline-success" name="action" value="reimburse">Reembolso conferido</button>@endif
                            </div>
                        </form>
                    @endif
                </details>
            @empty<p class="text-muted">Nenhum registro encontrado.</p>@endforelse
            {{ $records->links() }}
        </div></div>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Mensagens com processamento pendente</h2>
            @forelse($messages as $message)<p class="small border-bottom py-1">#{{ $message->id }} · {{ $message->error_code ?? $message->state }} — {{ \Illuminate\Support\Str::limit($message->body, 200) }}</p>@empty<p class="text-muted">Nenhuma pendência técnica.</p>@endforelse
        </div></div>
        <div class="card"><div class="card-body"><h2 class="h6">Histórico de revisões</h2>
            @forelse($revisions as $revision)<details class="border-bottom py-2"><summary>#{{ $revision->assistant_record_id }} · {{ $revision->actor }} · {{ $revision->reason }}</summary><p class="small text-muted">{{ $revision->created_at }}</p><pre class="small text-wrap">{{ $revision->before }}</pre><pre class="small text-wrap">{{ $revision->after }}</pre></details>@empty<p class="text-muted">Nenhuma revisão registrada.</p>@endforelse
        </div></div>
    @endif
</div>
@endsection


