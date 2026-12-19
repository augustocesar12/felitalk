@extends('layouts.painel')
@section('title', 'Vendas digitais')
@section('content')
<div class="page-header">
    <div><h1>Vendas digitais</h1><p>Catálogo, pedidos e acessos às apostilas.</p></div>
</div>
@if(session('status')) <div class="alert alert-success">{{ session('status') }}</div> @endif
@if($errors->any()) <div class="alert alert-danger">{{ $errors->first() }}</div> @endif
@if(session('download_link'))
    <div class="alert alert-info">Link temporário para compartilhar com o comprador
        <input class="form-control" readonly value="{{ session('download_link') }}">
    </div>
@endif
<div class="erpro-card mb-3">
    <h2>Atendimento automático</h2>
    <p>Com a automação desligada, a equipe pode vender pela conversa no aplicativo.</p>
    <form method="POST" action="{{ route('digital-sales.automation') }}">
        @csrf
        <input type="hidden" name="enabled" value="0">
        <label><input type="checkbox" name="enabled" value="1" @checked($automationEnabled)> Habilitar integração automática de vendas</label>
        <button class="btn btn-primary">Salvar</button>
    </form>
</div>
<div class="erpro-card mb-3">
    <h2>Cadastrar apostila</h2>
    <form method="POST" enctype="multipart/form-data" action="{{ route('digital-sales.products.store') }}" class="row g-3">
        @csrf
        <div class="col-md-5"><label class="form-label">Nome</label><input class="form-control" name="name" required maxlength="255"></div>
        <div class="col-md-3"><label class="form-label">Preço em centavos</label><input class="form-control" type="number" name="price_cents" min="1" required placeholder="Ex. 2500"></div>
        <div class="col-md-4"><label class="form-label">PDF</label><input class="form-control" type="file" name="pdf" accept="application/pdf,.pdf" required></div>
        <div class="col-12"><label class="form-label">Descrição</label><textarea class="form-control" name="description"></textarea></div>
        <div class="col-12"><button class="btn btn-primary">Cadastrar</button></div>
    </form>
</div>
<div class="erpro-card mb-3">
    <h2>Catálogo</h2>
    <div class="table-responsive"><table class="table"><thead><tr><th>Produto</th><th>Preço</th><th>Estado</th><th></th></tr></thead><tbody>
    @forelse($products as $product)
        <tr><td>{{ $product->name }}</td><td>R$ {{ number_format($product->price_cents / 100, 2, ',', '.') }}</td>
        <td>{{ $product->is_active ? 'Ativo' : 'Inativo' }}</td><td>
        <form method="POST" action="{{ route('digital-sales.products.toggle', $product->id) }}">@csrf
            <button class="btn btn-sm btn-outline-secondary">{{ $product->is_active ? 'Desativar' : 'Ativar' }}</button>
        </form></td></tr>
    @empty <tr><td colspan="4">Nenhum produto cadastrado.</td></tr> @endforelse
    </tbody></table></div>
</div>
<div class="erpro-card mb-3">
    <h2>Venda manual</h2>
    <form method="POST" action="{{ route('digital-sales.orders.store') }}" class="row g-3">
        @csrf
        <div class="col-md-4"><label class="form-label">Nome do comprador</label><input class="form-control" name="buyer_name" required></div>
        <div class="col-md-4"><label class="form-label">E-mail</label><input class="form-control" type="email" name="buyer_email" required></div>
        <div class="col-md-4"><label class="form-label">Telefone</label><input class="form-control" name="buyer_phone"></div>
        <div class="col-12"><label class="form-label">Produtos</label><select class="form-select" multiple name="products[]" required>
            @foreach($products->where('is_active', true) as $product)<option value="{{ $product->id }}">{{ $product->name }}</option>@endforeach
        </select></div>
        <div class="col-12"><button class="btn btn-primary">Criar pedido pendente</button></div>
    </form>
    <div class="table-responsive mt-3"><table class="table"><thead><tr><th>Pedido</th><th>Comprador</th><th>Total</th><th>Estado</th><th>Ações</th></tr></thead><tbody>
    @forelse($orders as $order)
        <tr><td>{{ $order->id }}</td><td>{{ $order->buyer_name }}</td><td>R$ {{ number_format($order->total_cents / 100, 2, ',', '.') }}</td><td>{{ $order->status }}</td><td>
        @if($order->status === 'pending' && $order->payment_url)
            <a href="{{ $order->payment_url }}" target="_blank" rel="noopener noreferrer">Abrir cobrança</a>
            <input class="form-control" readonly value="{{ $order->payment_url }}">
        @elseif($order->status === 'pending')
            <form method="POST" action="{{ route('digital-sales.orders.charge', $order->id) }}">@csrf
                <select class="form-select" name="department" required>
                    <option value="">Conta Asaas</option>
                    @foreach($departments as $department)<option value="{{ $department->id }}">{{ $department->name }}</option>@endforeach
                </select>
                <input class="form-control" name="document" placeholder="CPF/CNPJ do comprador" required>
                <button class="btn btn-sm btn-primary">Gerar cobrança</button>
            </form>
        @elseif($order->status === 'paid')
            <form method="POST" action="{{ route('digital-sales.orders.resend', $order->id) }}">@csrf
                <button class="btn btn-sm btn-outline-primary">Reenviar acesso</button>
            </form>
        @endif
        </td></tr>
    @empty <tr><td colspan="5">Nenhum pedido.</td></tr> @endforelse
    </tbody></table></div>
</div>
<div class="erpro-card mb-3">
    <h2>Cortesias e acessos</h2>
    <form method="POST" action="{{ route('digital-sales.courtesies.store') }}" class="row g-3">
        @csrf
        <div class="col-md-4"><label class="form-label">Produto</label><select class="form-select" name="product" required>
            @foreach($products->where('is_active', true) as $product)<option value="{{ $product->id }}">{{ $product->name }}</option>@endforeach
        </select></div>
        <div class="col-md-4"><label class="form-label">E-mail</label><input class="form-control" type="email" name="email" required></div>
        <div class="col-md-4"><label class="form-label">Validade opcional</label><input class="form-control" type="datetime-local" name="expires_at"></div>
        <div class="col-12"><label class="form-label">Motivo</label><input class="form-control" name="reason" required maxlength="1000"></div>
        <div class="col-12"><button class="btn btn-primary">Conceder cortesia</button></div>
    </form>
    <div class="table-responsive mt-3"><table class="table"><thead><tr><th>Comprador</th><th>Origem</th><th>Estado</th><th>Ações</th></tr></thead><tbody>
    @forelse($grants as $grant)
        <tr><td>{{ $grant->buyer_email }}</td><td>{{ $grant->source }}</td><td>{{ $grant->isUsable() ? 'Ativo' : 'Encerrado' }}</td><td>
        @if($grant->isUsable())
            <form method="POST" class="d-inline" action="{{ route('digital-sales.grants.link', $grant->id) }}">@csrf<button class="btn btn-sm btn-outline-primary">Gerar link</button></form>
            <form method="POST" class="d-inline" action="{{ route('digital-sales.grants.revoke', $grant->id) }}">@csrf<button class="btn btn-sm btn-outline-danger">Revogar</button></form>
        @endif
        </td></tr>
    @empty <tr><td colspan="4">Nenhum acesso concedido.</td></tr> @endforelse
    </tbody></table></div>
</div>
<div class="erpro-card mb-3">
    <h2>Base de respostas</h2>
    <p>Cadastre respostas aprovadas para consulta pelo assistente.</p>
    <form method="POST" action="{{ route('digital-sales.knowledge.store') }}" class="row g-3">@csrf
        <div class="col-12"><label class="form-label">Pergunta</label><input class="form-control" name="question" maxlength="255" required></div>
        <div class="col-12"><label class="form-label">Resposta</label><textarea class="form-control" name="answer" maxlength="10000" required></textarea></div>
        <div class="col-12"><button class="btn btn-primary">Cadastrar resposta</button></div>
    </form>
    @foreach($knowledge as $entry)
        <div class="mt-3"><strong>{{ $entry->question }}</strong><p>{{ $entry->answer }}</p>
        <form method="POST" action="{{ route('digital-sales.knowledge.toggle', $entry->id) }}">@csrf
            <button class="btn btn-sm btn-outline-secondary">{{ $entry->is_active ? 'Desativar' : 'Ativar' }}</button>
        </form></div>
    @endforeach
</div>
<p>Portal do comprador <a href="{{ route('digital-portal.login', auth()->user()->organization_id) }}">Abrir página de acesso</a></p>
@endsection
