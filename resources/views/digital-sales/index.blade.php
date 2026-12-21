@extends('layouts.painel')
@section('title', 'Vendas digitais')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div><h1 class="mb-1">Vendas digitais</h1><p class="text-muted mb-0">Gerencie apostilas, combos, pedidos e acessos.</p></div>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createProduct"><i class="bi bi-plus-lg"></i> Novo produto ou combo</button>
</div>
@if(session('status')) <div class="alert alert-success">{{ session('status') }}</div> @endif
@if($errors->any()) <div class="alert alert-danger">{{ $errors->first() }}</div> @endif
@if(session('download_link'))
    <div class="alert alert-info">Link permanente do portal para compartilhar
        <input class="form-control" readonly value="{{ session('download_link') }}">
    </div>
@endif
@php
    $files = $products->where('kind', 'file');
@endphp
<div class="erpro-card mb-3">
    <form method="POST" action="{{ route('digital-sales.automation') }}" class="d-flex flex-wrap align-items-center gap-3">
        @csrf
        <input type="hidden" name="enabled" value="0">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" id="autoSales" name="enabled" value="1" @checked($automationEnabled)>
            <label class="form-check-label" for="autoSales">Atendimento automático de vendas</label>
        </div>
        <button class="btn btn-sm btn-outline-primary">Salvar configuração</button>
        <small class="text-muted">A venda manual continua disponível.</small>
    </form>
</div>
<div class="erpro-card">
    <ul class="nav nav-tabs mb-4" role="tablist">
        @foreach(['catalog' => 'Catálogo', 'orders' => 'Pedidos', 'grants' => 'Acessos e cortesias', 'knowledge' => 'Base de respostas'] as $tab => $label)
            <li class="nav-item" role="presentation"><button class="nav-link {{ $loop->first ? 'active' : '' }}" id="tab-{{ $tab }}" data-bs-toggle="tab" data-bs-target="#pane-{{ $tab }}" type="button" role="tab" aria-controls="pane-{{ $tab }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">{{ $label }}</button></li>
        @endforeach
    </ul>
    <div class="tab-content">
        <section class="tab-pane fade show active" id="pane-catalog" role="tabpanel" aria-labelledby="tab-catalog">
            <h2>Catálogo</h2>
            <p class="text-muted">Combos reúnem arquivos cadastrados e têm preço próprio.</p>
            <table class="table table-striped align-middle js-erpro-datatable" data-datatable-mode="full">
                <thead><tr><th>Nome</th><th>Tipo</th><th>Arquivos</th><th>Preço</th><th>Status</th><th class="no-sort">Ações</th></tr></thead>
                <tbody>
                @foreach($products as $product)
                    <tr>
                        <td>{{ $product->name }}</td><td>{{ $product->isBundle() ? 'Combo' : 'PDF' }}</td>
                        <td>{{ $product->isBundle() ? $product->components->pluck('name')->join(', ') : '1 arquivo' }}</td>
                        <td>R$ {{ number_format($product->price_cents / 100, 2, ',', '.') }}</td>
                        <td><span class="badge {{ $product->is_active ? 'bg-success' : 'bg-secondary' }}">{{ $product->is_active ? 'Ativo' : 'Inativo' }}</span></td>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-primary js-edit-product"
                                data-product="{{ json_encode(['id' => $product->id, 'name' => $product->name, 'description' => $product->description, 'price' => number_format($product->price_cents / 100, 2, '.', ''), 'kind' => $product->kind, 'components' => $product->components->pluck('id')->values(), 'url' => route('digital-sales.products.update', $product->id)]) }}">Editar</button>
                            <form class="d-inline" method="POST" action="{{ route('digital-sales.products.toggle', $product->id) }}">@csrf
                                <button class="btn btn-sm btn-outline-secondary">{{ $product->is_active ? 'Desativar' : 'Ativar' }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </section>
        <section class="tab-pane fade" id="pane-orders" role="tabpanel" aria-labelledby="tab-orders">
            <h2>Pedidos</h2>
            <div class="mb-3">
                <a class="btn btn-primary" href="{{ route('digital-sales.assisted-sale') }}">Liberar venda de uma conversa</a>
                <button class="btn btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#manualOrder">Nova venda manual</button>
                <form id="manualOrder" class="collapse row g-3 mt-2" method="POST" action="{{ route('digital-sales.orders.store') }}">
                    @csrf
                    <div class="col-md-4"><label class="form-label">Comprador</label><input class="form-control" name="buyer_name" required></div>
                    <div class="col-md-4"><label class="form-label">E-mail</label><input class="form-control" type="email" name="buyer_email" required></div>
                    <div class="col-md-4"><label class="form-label">Telefone</label><input class="form-control" name="buyer_phone"></div>
                    <div class="col-12"><label class="form-label">Produtos e combos</label><select class="form-select" name="products[]" multiple required>
                        @foreach($products->where('is_active', true) as $p)<option value="{{ $p->id }}">{{ $p->name }} · R$ {{ number_format($p->price_cents / 100, 2, ',', '.') }}</option>@endforeach
                    </select></div>
                    <div class="col-12"><button class="btn btn-primary">Criar pedido pendente</button></div>
                </form>
            </div>
            <table class="table table-striped align-middle js-erpro-datatable" data-datatable-mode="full">
                <thead><tr><th>Pedido</th><th>Comprador</th><th>Total</th><th>Status</th><th class="no-sort">Ações</th></tr></thead>
                <tbody>
                @foreach($orders as $order)
                    <tr><td>#{{ $order->id }}</td><td>{{ $order->buyer_name }}</td><td>R$ {{ number_format($order->total_cents / 100, 2, ',', '.') }}</td>
                    <td>{{ ['pending' => 'Pendente', 'paid' => 'Pago', 'reversed' => 'Estornado'][$order->status] ?? $order->status }}</td><td>
                    @if(!$order->buyer_email && in_array($order->status, ['pending', 'paid'], true))
                        <form method="POST" action="{{ route('digital-sales.orders.bind-email', $order->id) }}" class="d-flex flex-wrap gap-1 mb-2">@csrf
                            <input type="text" name="buyer_name" class="form-control form-control-sm" value="{{ $order->buyer_name }}" placeholder="Nome confirmado" aria-label="Nome confirmado do comprador" required maxlength="255">
                            <input type="email" name="buyer_email" class="form-control form-control-sm" placeholder="E-mail confirmado" required>
                            <label class="small"><input type="checkbox" name="confirmed" value="1" required> Conferi com o comprador</label>
                            <button class="btn btn-sm btn-outline-primary">Confirmar dados</button>
                        </form>
                    @endif
                    @if($order->status === 'pending' && $order->payment_url)
                        <a class="btn btn-sm btn-outline-primary" href="{{ $order->payment_url }}" target="_blank" rel="noopener noreferrer">Abrir cobrança</a>
                    @elseif($order->status === 'pending' && !$order->payment_provider)
                        <form method="POST" action="{{ route('digital-sales.orders.charge', $order->id) }}" class="d-flex flex-wrap gap-1">@csrf
                            <select class="form-select form-select-sm" name="department" required><option value="">Conta Asaas</option>
                            @foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select>
                            <input class="form-control form-control-sm" name="document" placeholder="CPF/CNPJ" required>
                            <button class="btn btn-sm btn-primary">Gerar cobrança</button>
                        </form>
                    @elseif($order->status === 'paid' && $order->buyer_email)
                        <form method="POST" action="{{ route('digital-sales.orders.resend', $order->id) }}">@csrf
                            <button class="btn btn-sm btn-outline-primary">Reenviar acesso</button>
                        </form>
                    @endif
                    </td></tr>
                @endforeach
                </tbody>
            </table>
            <small class="text-muted">Últimos 100 pedidos.</small>
        </section>
        <section class="tab-pane fade" id="pane-grants" role="tabpanel" aria-labelledby="tab-grants">
            <h2>Acessos e cortesias</h2>
            <button class="btn btn-outline-primary mb-3" type="button" data-bs-toggle="collapse" data-bs-target="#courtesyForm">Conceder cortesia</button>
            <form id="courtesyForm" class="collapse row g-3 mb-3" method="POST" action="{{ route('digital-sales.courtesies.store') }}">@csrf
                <div class="col-md-4"><label class="form-label">Nome do beneficiário</label><input class="form-control" name="buyer_name" required maxlength="255"></div>
                <div class="col-md-4"><label class="form-label">Produto ou combo</label><select class="form-select" name="product" required>
                @foreach($products->where('is_active', true) as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label">E-mail</label><input class="form-control" type="email" name="email" required></div>
                <div class="col-md-4"><label class="form-label">Validade opcional</label><input class="form-control" type="datetime-local" name="expires_at"></div>
                <div class="col-12"><label class="form-label">Motivo</label><input class="form-control" name="reason" maxlength="1000" required></div>
                <div class="col-12"><button class="btn btn-primary">Conceder acesso</button></div>
            </form>
            <table class="table table-striped align-middle js-erpro-datatable" data-datatable-mode="full">
                <thead><tr><th>Comprador</th><th>Produto</th><th>Origem</th><th>Status</th><th class="no-sort">Ações</th></tr></thead>
                <tbody>
                @foreach($grants as $grant)
                    <tr><td>{{ $grant->buyer_email ?? 'Contato WhatsApp' }}</td><td>{{ $products->firstWhere('id', $grant->digital_product_id)?->name ?? 'Produto' }}</td>
                    <td>{{ $grant->source }}</td><td>{{ $grant->isUsable() ? 'Ativo' : 'Encerrado' }}</td><td>
                    @if($grant->isUsable())
                        <form class="d-inline" method="POST" action="{{ route('digital-sales.grants.link', $grant->id) }}">@csrf<button class="btn btn-sm btn-outline-primary">Gerar link</button></form>
                        <form class="d-inline" method="POST" action="{{ route('digital-sales.grants.links.revoke', $grant->id) }}">@csrf<button class="btn btn-sm btn-outline-secondary">Revogar links</button></form>
                        <form class="d-inline" method="POST" action="{{ route('digital-sales.grants.revoke', $grant->id) }}">@csrf<button class="btn btn-sm btn-outline-danger">Revogar</button></form>
                    @endif
                    </td></tr>
                @endforeach
                </tbody>
            </table>
            <small class="text-muted">Últimos 100 acessos.</small>
        </section>
        <section class="tab-pane fade" id="pane-knowledge" role="tabpanel" aria-labelledby="tab-knowledge">
            <h2>Base de respostas</h2><p class="text-muted">Respostas aprovadas para consulta pelo assistente.</p>
            <button class="btn btn-outline-primary mb-3" type="button" data-bs-toggle="collapse" data-bs-target="#knowledgeForm">Nova resposta</button>
            <form id="knowledgeForm" class="collapse row g-3 mb-3" method="POST" action="{{ route('digital-sales.knowledge.store') }}">@csrf
                <div class="col-12"><label class="form-label">Pergunta</label><input class="form-control" name="question" maxlength="255" required></div>
                <div class="col-12"><label class="form-label">Resposta</label><textarea class="form-control" name="answer" maxlength="10000" required></textarea></div>
                <div class="col-12"><button class="btn btn-primary">Cadastrar</button></div>
            </form>
            <table class="table table-striped align-middle js-erpro-datatable" data-datatable-mode="full">
                <thead><tr><th>Pergunta</th><th>Resposta</th><th>Status</th><th class="no-sort">Ações</th></tr></thead>
                <tbody>
                @foreach($knowledge as $entry)
                    <tr><td>{{ $entry->question }}</td><td>{{ $entry->answer }}</td><td>{{ $entry->is_active ? 'Ativa' : 'Inativa' }}</td><td>
                        <button class="btn btn-sm btn-outline-primary js-edit-knowledge" type="button"
                            data-entry="{{ json_encode(['id' => $entry->id, 'question' => $entry->question, 'answer' => $entry->answer, 'url' => route('digital-sales.knowledge.update', $entry->id)]) }}">Editar</button>
                        <form class="d-inline" method="POST" action="{{ route('digital-sales.knowledge.toggle', $entry->id) }}">@csrf
                            <button class="btn btn-sm btn-outline-secondary">{{ $entry->is_active ? 'Desativar' : 'Ativar' }}</button>
                        </form>
                    </td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
    </div>
</div>
<p class="mt-3">Portal do comprador <a href="{{ route('digital-portal.login', auth()->user()->organization_id) }}">Abrir página de acesso</a></p>
<div class="modal fade" id="createProduct" tabindex="-1" aria-labelledby="productModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg"><div class="modal-content">
        <form id="productForm" method="POST" enctype="multipart/form-data" action="{{ route('digital-sales.products.store') }}">
            @csrf
            <input type="hidden" name="_method" id="productMethod" value="POST" disabled>
            <input type="hidden" name="form_mode" id="productMode" value="create">
            <input type="hidden" name="product_id" id="productId">
            <div class="modal-header"><h2 class="modal-title fs-5" id="productModalTitle">Novo produto ou combo</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
            <div class="modal-body row g-3">
                <div class="col-md-4"><label for="productKind" class="form-label">Tipo</label>
                    <select class="form-select" id="productKind" name="kind"><option value="file">Arquivo PDF</option><option value="bundle">Combo</option></select>
                </div>
                <div class="col-md-8"><label for="productName" class="form-label">Nome</label><input id="productName" class="form-control" name="name" maxlength="255" required></div>
                <div class="col-md-4"><label for="productPrice" class="form-label">Preço (R$)</label><input id="productPrice" class="form-control" name="price" inputmode="decimal" placeholder="25,00" required></div>
                <div class="col-md-8" id="pdfField"><label for="productPdf" class="form-label">PDF</label><input class="form-control" id="productPdf" type="file" name="pdf" accept=".pdf,application/pdf"></div>
                <div class="col-12 d-none" id="componentField"><label for="productComponents" class="form-label">Arquivos do combo</label>
                    <select class="form-select" id="productComponents" name="components[]" multiple>
                        @foreach($files as $file)<option value="{{ $file->id }}">{{ $file->name }}{{ $file->is_active ? '' : ' (inativo)' }}</option>@endforeach
                    </select>
                    <div class="form-text">Selecione pelo menos dois arquivos cadastrados. A composição fica protegida após o primeiro pedido ou cortesia.</div>
                </div>
                <div class="col-12"><label for="productDescription" class="form-label">Descrição</label><textarea id="productDescription" class="form-control" name="description" maxlength="10000"></textarea></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button><button class="btn btn-primary">Salvar</button></div>
        </form>
    </div></div>
</div>
<div class="modal fade" id="editKnowledge" tabindex="-1" aria-labelledby="knowledgeTitle" aria-hidden="true">
    <div class="modal-dialog"><div class="modal-content">
        <form id="knowledgeEditForm" method="POST">@csrf @method('PUT')
            <input type="hidden" name="form_mode" value="knowledge-edit">
            <input type="hidden" name="entry_id" id="editEntryId">
            <div class="modal-header"><h2 id="knowledgeTitle" class="modal-title fs-5">Editar resposta</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
            <div class="modal-body">
                <label for="editQuestion" class="form-label">Pergunta</label><input id="editQuestion" class="form-control mb-3" name="question" required maxlength="255">
                <label for="editAnswer" class="form-label">Resposta</label><textarea id="editAnswer" class="form-control" name="answer" required maxlength="10000"></textarea>
            </div>
            <div class="modal-footer"><button class="btn btn-primary">Salvar</button></div>
        </form>
    </div></div>
</div>
@endsection
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('productForm');
    const modal = document.getElementById('createProduct');
    const kind = document.getElementById('productKind');
    const components = document.getElementById('productComponents');
    const pdf = document.getElementById('productPdf');
    const storeUrl = @json(route('digital-sales.products.store'));
    function updateFields(editing) {
        const bundle = kind.value === 'bundle';
        document.getElementById('pdfField').classList.toggle('d-none', bundle || editing);
        document.getElementById('componentField').classList.toggle('d-none', !bundle);
        pdf.disabled = bundle || editing;
        pdf.required = !bundle && !editing;
        components.disabled = !bundle;
        components.required = bundle;
        kind.disabled = editing;
    }
    function resetProduct() {
        form.reset();
        form.action = storeUrl;
        document.getElementById('productMethod').disabled = true;
        document.getElementById('productMode').value = 'create';
        document.getElementById('productId').value = '';
        document.getElementById('productModalTitle').textContent = 'Novo produto ou combo';
        updateFields(false);
        if (window.jQuery && jQuery.fn.select2 && jQuery(components).data('select2')) jQuery(components).val(null).trigger('change');
    }
    function fillProduct(data) {
        resetProduct();
        form.action = data.url;
        document.getElementById('productMethod').disabled = false;
        document.getElementById('productMode').value = 'edit';
        document.getElementById('productId').value = data.id;
        document.getElementById('productModalTitle').textContent = 'Editar produto';
        kind.value = data.kind;
        document.getElementById('productName').value = data.name;
        document.getElementById('productPrice').value = data.price;
        document.getElementById('productDescription').value = data.description || '';
        Array.from(components.options).forEach(option => option.selected = data.components.map(String).includes(option.value));
        if (window.jQuery && jQuery.fn.select2 && jQuery(components).data('select2')) jQuery(components).trigger('change');
        updateFields(true);
    }
    modal.addEventListener('show.bs.modal', function (event) {
        if (event.relatedTarget && event.relatedTarget.matches('[data-bs-target="#createProduct"]')) resetProduct();
    });
    kind.addEventListener('change', () => updateFields(false));
    document.querySelectorAll('.js-edit-product').forEach(button => button.addEventListener('click', function () {
        fillProduct(JSON.parse(this.dataset.product));
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }));
    document.querySelectorAll('.js-edit-knowledge').forEach(button => button.addEventListener('click', function () {
        const data = JSON.parse(this.dataset.entry);
        document.getElementById('knowledgeEditForm').action = data.url;
        document.getElementById('editEntryId').value = data.id;
        document.getElementById('editQuestion').value = data.question;
        document.getElementById('editAnswer').value = data.answer;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('editKnowledge')).show();
    }));
    const tabs = document.querySelectorAll('[data-bs-toggle="tab"]');
    tabs.forEach(tab => tab.addEventListener('shown.bs.tab', function () {
        history.replaceState(null, '', '#' + this.id.replace('tab-', ''));
        try { sessionStorage.setItem('digital-sales-tab', this.id); } catch (_) {}
        if (window.jQuery && jQuery.fn.DataTable) jQuery.fn.dataTable.tables({visible: true, api: true}).columns.adjust().responsive.recalc();
    }));
    let tabId = 'tab-' + location.hash.slice(1);
    if (!location.hash) {
        try { tabId = sessionStorage.getItem('digital-sales-tab') || tabId; } catch (_) {}
    }
    const selectedTab = document.getElementById(tabId);
    if (selectedTab && selectedTab.matches('[data-bs-toggle="tab"]')) bootstrap.Tab.getOrCreateInstance(selectedTab).show();
    updateFields(false);
    @if($errors->any() && in_array(old('form_mode'), ['create', 'edit'], true))
        const oldMode = @json(old('form_mode'));
        const oldId = @json(old('product_id'));
        if (oldMode === 'edit') {
            const button = Array.from(document.querySelectorAll('.js-edit-product')).find(b => String(JSON.parse(b.dataset.product).id) === String(oldId));
            if (button) fillProduct(JSON.parse(button.dataset.product));
        } else {
            resetProduct();
            kind.value = @json(old('kind', 'file'));
            updateFields(false);
        }
        document.getElementById('productName').value = @json(old('name'));
        document.getElementById('productPrice').value = @json(old('price'));
        document.getElementById('productDescription').value = @json(old('description'));
        const oldComponents = @json(old('components', []));
        Array.from(components.options).forEach(option => option.selected = oldComponents.map(String).includes(option.value));
        if (window.jQuery && jQuery.fn.select2 && jQuery(components).data('select2')) jQuery(components).trigger('change');
        bootstrap.Modal.getOrCreateInstance(modal).show();
    @endif
    @if($errors->any() && old('form_mode') === 'knowledge-edit')
        const entryButton = Array.from(document.querySelectorAll('.js-edit-knowledge')).find(
            b => String(JSON.parse(b.dataset.entry).id) === String(@json(old('entry_id')))
        );
        if (entryButton) {
            document.getElementById('knowledgeEditForm').action = JSON.parse(entryButton.dataset.entry).url;
            document.getElementById('editEntryId').value = @json(old('entry_id'));
            document.getElementById('editQuestion').value = @json(old('question'));
            document.getElementById('editAnswer').value = @json(old('answer'));
            bootstrap.Modal.getOrCreateInstance(document.getElementById('editKnowledge')).show();
        }
    @endif
});
</script>
@endpush
