@extends('layouts.painel')
@section('title', 'Inventario')

@section('content')
<div class="page-header">
    <div>
        <h1>Inventario tecnico</h1>
        <p>Controle de estoque para o modulo de chamados, com saldo atual, estoque minimo e historico de movimentacoes.</p>
    </div>
    <a href="{{ route('tickets.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar aos chamados
    </a>
</div>

@if(! ($inventoryModuleReady ?? true))
    <div class="alert-erpro alert-warning-erpro" style="margin-bottom:18px;">
        <i class="bi bi-exclamation-triangle-fill"></i>
        O modulo de inventario ainda nao foi criado neste banco. Rode <code>php artisan migrate</code> para aplicar as tabelas <code>inventory_items</code> e <code>inventory_movements</code>.
    </div>
@endif

<div style="display:grid;grid-template-columns:1.1fr 1.4fr;gap:18px;align-items:start;">
    <div class="erpro-card">
        <strong style="display:block;margin-bottom:14px;">Novo item</strong>
        <form method="POST" action="{{ route('inventory.store') }}" style="display:grid;gap:12px;">
            @csrf
            <div>
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" required>
            </div>
            <div style="display:grid;grid-template-columns:1fr 120px;gap:10px;">
                <div>
                    <label class="form-label-erpro">SKU / codigo</label>
                    <input type="text" name="sku" class="form-control-erpro">
                </div>
                <div>
                    <label class="form-label-erpro">Unidade</label>
                    <input type="text" name="unit" class="form-control-erpro" value="un" required>
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                <div>
                    <label class="form-label-erpro">Saldo atual</label>
                    <input type="number" min="0" name="current_stock" class="form-control-erpro" value="0" required>
                </div>
                <div>
                    <label class="form-label-erpro">Estoque minimo</label>
                    <input type="number" min="0" name="min_stock" class="form-control-erpro" value="0" required>
                </div>
            </div>
            <div>
                <label class="form-label-erpro">Descricao</label>
                <textarea name="description" rows="3" class="form-control-erpro"></textarea>
            </div>
            <button type="submit" class="btn-primary-erpro" @disabled(! ($inventoryModuleReady ?? true))><i class="bi bi-plus-circle"></i> Cadastrar item</button>
        </form>
    </div>

    <div style="display:grid;gap:18px;">
        <div class="erpro-card table-responsive-erpro">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;margin-bottom:12px;">
                <strong>Itens cadastrados</strong>
                <span style="font-size:12px;color:#64748b;">{{ $items->count() }} itens</span>
            </div>
            <table class="table-erpro">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Saldo</th>
                        <th>Minimo</th>
                        <th>Status</th>
                        <th>Atualizacao</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $item)
                        <tr>
                            <td>
                                <strong>{{ $item->name }}</strong>
                                <div style="font-size:12px;color:#64748b;">{{ $item->sku ?: 'Sem SKU' }}</div>
                            </td>
                            <td>{{ $item->current_stock }} {{ $item->unit }}</td>
                            <td>{{ $item->min_stock }} {{ $item->unit }}</td>
                            <td>
                                <span class="badge-erpro {{ $item->current_stock <= $item->min_stock ? 'badge-red' : 'badge-green' }}">
                                    {{ $item->current_stock <= $item->min_stock ? 'Baixo' : 'Ok' }}
                                </span>
                            </td>
                            <td>{{ $item->updated_at?->format('d/m/Y H:i') ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td colspan="5" style="background:#f8fafc;">
                                <form method="POST" action="{{ route('inventory.update', $item) }}" style="display:grid;grid-template-columns:1.2fr 1fr 90px 110px 110px auto;gap:8px;align-items:end;">
                                    @csrf
                                    @method('PUT')
                                    <div>
                                        <label class="form-label-erpro">Nome</label>
                                        <input type="text" name="name" class="form-control-erpro" value="{{ $item->name }}" required>
                                    </div>
                                    <div>
                                        <label class="form-label-erpro">SKU</label>
                                        <input type="text" name="sku" class="form-control-erpro" value="{{ $item->sku }}">
                                    </div>
                                    <div>
                                        <label class="form-label-erpro">Un</label>
                                        <input type="text" name="unit" class="form-control-erpro" value="{{ $item->unit }}" required>
                                    </div>
                                    <div>
                                        <label class="form-label-erpro">Saldo</label>
                                        <input type="number" min="0" name="current_stock" class="form-control-erpro" value="{{ $item->current_stock }}" required>
                                    </div>
                                    <div>
                                        <label class="form-label-erpro">Minimo</label>
                                        <input type="number" min="0" name="min_stock" class="form-control-erpro" value="{{ $item->min_stock }}" required>
                                    </div>
                                    <div>
                                        <label style="display:flex;gap:8px;align-items:center;font-size:13px;margin-bottom:10px;">
                                            <input type="checkbox" name="is_active" value="1" @checked($item->is_active)> Ativo
                                        </label>
                                        <button type="submit" class="btn-outline-erpro" style="width:100%;" @disabled(! ($inventoryModuleReady ?? true))>Salvar</button>
                                    </div>
                                    <input type="hidden" name="description" value="{{ $item->description }}">
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" style="text-align:center;color:#9ca3af;">Nenhum item cadastrado.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="erpro-card table-responsive-erpro">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;margin-bottom:12px;">
                <strong>Movimentacoes recentes</strong>
                <span style="font-size:12px;color:#64748b;">Ultimos 20 registros</span>
            </div>
            <table class="table-erpro">
                <thead>
                    <tr>
                        <th>Data</th>
                        <th>Item</th>
                        <th>Tipo</th>
                        <th>Qtde</th>
                        <th>Chamado</th>
                        <th>Responsavel</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentMovements as $movement)
                        <tr>
                            <td>{{ $movement->created_at?->format('d/m/Y H:i') ?? '-' }}</td>
                            <td>{{ $movement->item?->name ?? '-' }}</td>
                            <td>{{ \App\Models\InventoryMovement::typeLabel($movement->type) }}</td>
                            <td>{{ $movement->quantity }}</td>
                            <td>
                                @if($movement->conversation)
                                    <a href="{{ route('tickets.show', $movement->conversation) }}">{{ $movement->conversation->internalReferenceCode() }}</a>
                                @else
                                    -
                                @endif
                            </td>
                            <td>{{ $movement->user?->name ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="text-align:center;color:#9ca3af;">Nenhuma movimentacao registrada.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
