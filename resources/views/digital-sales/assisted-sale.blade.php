@extends('layouts.painel')
@section('title', 'Liberar venda digital')
@section('content')
<div class="erpro-card">
    <h1 class="h4">Liberar venda de uma conversa</h1>
    <a href="{{ route('digital-sales.index') }}">Voltar para vendas digitais</a>
    @if($errors->any()) <div class="alert alert-danger mt-3">{{ $errors->first() }}</div> @endif
    <form method="GET" action="{{ route('digital-sales.assisted-sale') }}" class="row g-3 my-2">
        <div class="col-md-8">
            <label class="form-label" for="chatSearch">Buscar conversa por nome ou telefone</label>
            <input id="chatSearch" class="form-control" name="q" value="{{ $search }}">
        </div>
        <div class="col-md-4 align-self-end"><button class="btn btn-outline-primary">Pesquisar</button></div>
        <div class="col-md-8">
            <label class="form-label" for="chatSelect">Conversa (até 50 recentes por pesquisa)</label>
            <select id="chatSelect" class="form-select" name="conversation">
                <option value="">Selecione</option>
                @foreach($chats as $chat)
                    <option value="{{ $chat->id }}" @selected($selected?->id === $chat->id)>#{{ $chat->id }} · {{ $chat->contact->name }} · {{ $chat->contact->phone }} · {{ $chat->whatsappInstance->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4 align-self-end"><button class="btn btn-primary">Carregar dados</button></div>
    </form>
    @if($selected)
        <hr>
        <p>Conversa #{{ $selected->id }} · {{ $suggestions['phone'] }} · {{ $selected->whatsappInstance->name }}</p>
        <form method="POST" action="{{ route('digital-sales.assisted-sale.release') }}" class="row g-3">
            @csrf
            <input type="hidden" name="conversation" value="{{ $selected->id }}">
            <input type="hidden" name="attempt" value="{{ old('attempt', $attempt) }}">
            <div class="col-md-6">
                <label class="form-label" for="buyerName">Nome do comprador</label>
                <input id="buyerName" class="form-control" name="buyer_name" value="{{ old('buyer_name', $suggestions['name']) }}" required maxlength="255">
                <div class="form-text">Confirme o nome que aparecerá no PDF. O nome do WhatsApp é apenas uma sugestão e pode ser alterado.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="buyerEmail">E-mail do comprador</label>
                <input id="buyerEmail" class="form-control" name="buyer_email" type="email" list="suggestedEmails" value="{{ old('buyer_email', $suggestions['email']) }}" required maxlength="255" autocomplete="off">
                <datalist id="suggestedEmails">
                    @foreach($suggestions['emails'] as $email)<option value="{{ $email }}"></option>@endforeach
                </datalist>
                @if(count($suggestions['emails']) > 1)
                    <small class="text-warning">Há mais de um e-mail na conversa ou cadastro. Escolha e confirme o correto.</small>
                    <ul class="small mb-0">@foreach($suggestions['emails'] as $email)<li>{{ $email }}</li>@endforeach</ul>
                @elseif(count($suggestions['emails']) === 1)
                    <small class="text-muted">E-mail sugerido pelo cadastro ou pelas mensagens recebidas. Confirme com o comprador.</small>
                @else
                    <small class="text-muted">Nenhum e-mail localizado. Informe o e-mail confirmado pelo comprador.</small>
                @endif
            </div>
            <div class="col-12">
                <label for="saleProducts" class="form-label">Produtos e combos</label>
                <select id="saleProducts" class="form-select" name="products[]" multiple required size="6">
                    @foreach($products as $product)
                        <option value="{{ $product->id }}" @selected(in_array((string) $product->id, old('products', [])))>{{ $product->name }} · R$ {{ number_format($product->price_cents / 100, 2, ',', '.') }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-12"><label class="form-label" for="paymentReference">Referência do pagamento (opcional)</label><input id="paymentReference" class="form-control" name="reference" value="{{ old('reference') }}" maxlength="255"></div>
            <div class="col-12 form-check ms-2">
                <input type="checkbox" id="confirmed" class="form-check-input" name="confirmed" value="1" required>
                <label for="confirmed" class="form-check-label">Conferi o comprador, o e-mail, os produtos e recebi o pagamento externamente.</label>
            </div>
            <div class="col-12"><button class="btn btn-success">Confirmar venda e solicitar envio de acesso</button></div>
        </form>
    @endif
</div>
@endsection
