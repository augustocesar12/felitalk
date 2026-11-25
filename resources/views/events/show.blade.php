@extends('layouts.painel')
@section('title', $event->name)
@section('content')
<div class="page-header"><div><h1>{{ $event->name }}</h1><p>{{ $event->starts_at->format('d/m/Y H:i') }} · {{ $event->location ?: 'Local não informado' }}</p></div><div style="display:flex;gap:8px;"><a href="{{ route('events.index') }}" class="btn-outline-erpro">Voltar</a><a href="{{ route('events.edit', $event) }}" class="btn-primary-erpro">Editar evento</a></div></div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:12px;margin-bottom:18px;">
@foreach(['total'=>'Total','available'=>'Disponíveis','locked'=>'Em carrinho','awaiting_payment'=>'Aguardando PIX','sold'=>'Vendidas','blocked'=>'Bloqueadas'] as $key=>$label)<div class="erpro-card" style="padding:16px;"><div style="font-size:12px;color:#64748b;">{{ $label }}</div><strong style="font-size:26px;">{{ $stats[$key] }}</strong></div>@endforeach
</div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:18px;">@foreach(['potential'=>'Valor potencial','sold_amount'=>'Valor vendido','awaiting_amount'=>'Aguardando pagamento'] as $key=>$label)<div class="erpro-card" style="padding:16px;"><div style="font-size:12px;color:#64748b;">{{ $label }}</div><strong>{{ \App\Support\BrazilianMoney::format($stats[$key]) }}</strong></div>@endforeach</div>

@if($event->carts->whereIn('status', ['open','checkout','awaiting_payment'])->isNotEmpty())
<div class="erpro-card" style="padding:20px;margin-bottom:18px;">
    <h2 style="font-size:18px;">Carrinhos ativos</h2>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>#</th><th>Status</th><th>Total</th><th>Expira</th><th>Homologação PagBank</th><th></th></tr></thead>
            <tbody>
                @foreach($event->carts->whereIn('status', ['open','checkout','awaiting_payment']) as $cart)
                    @php
                        $cartPayment = $cart->payment;
                        $cartHomologation = $cartPayment?->provider === 'pagbank'
                            ? ($cartPayment->provider_payload['local_homologation'] ?? [])
                            : [];
                    @endphp
                    <tr>
                        <td>{{ $cart->id }}</td>
                        <td>{{ $cart->status }}</td>
                        <td>{{ $cart->formattedTotal() }}</td>
                        <td>{{ $cart->expires_at->format('d/m/Y H:i') }}</td>
                        <td>
                            @if(!empty($cartHomologation['request_path']) && !empty($cartHomologation['response_path']))
                                <a href="{{ route('reports.payments.pagbank-homologation', [$cartPayment, 'request']) }}" class="btn-outline-erpro">Request</a>
                                <a href="{{ route('reports.payments.pagbank-homologation', [$cartPayment, 'response']) }}" class="btn-outline-erpro">Response</a>
                            @elseif($cartPayment?->provider === 'pagbank')
                                <small style="color:#b45309;">Não capturado</small>
                            @else
                                <small style="color:#64748b;">-</small>
                            @endif
                        </td>
                        <td><form method="POST" action="{{ route('events.carts.cancel', [$event,$cart]) }}" data-swal-confirm="true" data-swal-title="Cancelar carrinho?" data-swal-text="Todas as mesas serão liberadas.">@csrf<button class="btn-outline-erpro" type="submit">Cancelar</button></form></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

<div class="erpro-card" style="padding:20px;margin-bottom:18px;"><h2 style="font-size:18px;">Adicionar setor</h2><form method="POST" action="{{ route('events.sectors.store', $event) }}" class="row g-2">@csrf
<div class="col-md-3"><label class="form-label-erpro" for="sector-name">Nome do setor</label><input id="sector-name" required name="name" class="form-control-erpro" placeholder="Ex.: Ouro" value="{{ old('name') }}"></div>
<div class="col-md-2"><label class="form-label-erpro" for="sector-code">Código</label><input id="sector-code" required name="code" class="form-control-erpro" placeholder="Ex.: O" value="{{ old('code') }}"></div>
<div class="col-md-2"><label class="form-label-erpro" for="sector-price">Preço por mesa</label><input id="sector-price" required name="price" class="form-control-erpro js-money-input" placeholder="Ex.: 600,00" value="{{ old('price') }}"></div>
<div class="col-md-2"><label class="form-label-erpro" for="sector-capacity">Pessoas por mesa</label><input id="sector-capacity" required type="number" min="1" name="capacity_per_table" class="form-control-erpro" value="{{ old('capacity_per_table', 6) }}"></div>
<div class="col-md-1"><label class="form-label-erpro" for="sector-sequence">Ordem</label><input id="sector-sequence" type="number" min="0" name="sequence" class="form-control-erpro" value="{{ old('sequence', 0) }}"></div>
<input type="hidden" name="is_active" value="1"><div class="col-md-2" style="display:flex;align-items:flex-end;"><button class="btn-primary-erpro" style="width:100%;" type="submit">Adicionar</button></div></form></div>

@foreach($event->sectors as $sector)
<section class="erpro-card" style="padding:20px;margin-bottom:18px;">
<div style="display:flex;justify-content:space-between;gap:18px;align-items:flex-end;flex-wrap:wrap;"><div><h2 style="font-size:18px;margin:0;">{{ $sector->name }} <small style="color:#64748b;">{{ $sector->code }}</small></h2><div>{{ $sector->formattedPrice() }} · capacidade {{ $sector->capacity_per_table }}</div></div><form method="POST" action="{{ route('events.tables.generate', [$event,$sector]) }}" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">@csrf
<div><label class="form-label-erpro" for="table-prefix-{{ $sector->id }}">Prefixo</label><input id="table-prefix-{{ $sector->id }}" name="prefix" required value="{{ $sector->code }}" class="form-control-erpro" style="width:90px;" placeholder="Ex.: O"></div>
<div><label class="form-label-erpro" for="table-start-{{ $sector->id }}">Mesa inicial</label><input id="table-start-{{ $sector->id }}" name="start" type="number" required min="1" value="1" class="form-control-erpro" style="width:110px;"></div>
<div><label class="form-label-erpro" for="table-end-{{ $sector->id }}">Mesa final</label><input id="table-end-{{ $sector->id }}" name="end" type="number" required min="1" value="50" class="form-control-erpro" style="width:110px;"></div>
<button class="btn-outline-erpro" type="submit">Gerar mesas</button></form></div>
<div style="position:relative;min-height:360px;margin-top:18px;border:1px dashed #cbd5e1;border-radius:12px;background:#f8fafc;overflow:auto;">
@php $colors=['available'=>'#dcfce7','locked'=>'#fef3c7','awaiting_payment'=>'#dbeafe','sold'=>'#e5e7eb','blocked'=>'#fecaca']; @endphp
@foreach($sector->tables as $index=>$table)
@php $lock=$table->locks->first(); $status=($table->sold_payment_id || $table->manual_sale_id)?'sold':($table->is_blocked?'blocked':($lock?->status==='awaiting_payment'?'awaiting_payment':($lock?'locked':'available'))); @endphp
<button type="button" data-bs-toggle="modal" data-bs-target="#tableModal{{ $table->id }}" title="{{ $status }}" style="position:absolute;left:{{ $table->x ?? (($index%10)*82+14) }}px;top:{{ $table->y ?? (intdiv($index,10)*72+14) }}px;width:{{ $table->width ?? 62 }}px;height:{{ $table->height ?? 48 }}px;transform:rotate({{ $table->rotation }}deg);border:1px solid #94a3b8;border-radius:{{ $table->shape==='circle'?'50%':'8px' }};background:{{ $colors[$status] }};font-size:11px;font-weight:700;">{{ $table->number }}</button>
@php
    $soldPayment = $table->soldPayment;
    $manualSale = $table->manualSale;
    $payer = $soldPayment?->payer_snapshot ?? [];
    $buyerName = $manualSale?->buyer_name ?? $payer['payer_name'] ?? $soldPayment?->contact?->name ?? $soldPayment?->conversation?->contact?->name;
    $buyerPhone = $manualSale?->buyer_phone ?? $payer['phone'] ?? $soldPayment?->contact?->phone ?? $soldPayment?->conversation?->contact?->phone;
    $soldAt = $table->sold_at ?? $soldPayment?->paid_at;
    $soldHomologation = $soldPayment?->provider === 'pagbank' ? ($soldPayment->provider_payload['local_homologation'] ?? []) : [];
@endphp
<div class="modal fade" id="tableModal{{ $table->id }}" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('events.tables.update', [$event,$table]) }}">
                @csrf
                @method('PUT')
                <div class="modal-header">
                    <h5 class="modal-title">Mesa {{ $table->number }}</h5>
                    <button class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    @if($manualSale)
                        <section style="padding:14px;margin-bottom:16px;border:1px solid #cbd5e1;border-radius:10px;background:#f8fafc;">
                            <strong>Venda manual</strong>
                            <div>Comprador: {{ $buyerName }} · {{ $buyerPhone ?: 'Sem telefone' }}</div>
                            <div>Valor: {{ \App\Support\BrazilianMoney::format($manualSale->amount) }} · {{ $manualSale->payment_method }}</div>
                            <div>Registrada por {{ $manualSale->seller?->name ?? 'Usuário removido' }} em {{ $manualSale->sold_at->format('d/m/Y H:i') }}</div>
                            @if($manualSale->payment_reference)<div>Referência: {{ $manualSale->payment_reference }}</div>@endif
                        </section>
                    @endif
                    @if($soldPayment)
                        <section style="padding:14px;margin-bottom:16px;border:1px solid #cbd5e1;border-radius:10px;background:#f8fafc;">
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px;">
                                <strong>Detalhes da venda</strong>
                                <span style="padding:4px 9px;border-radius:999px;background:#dcfce7;color:#166534;font-size:12px;font-weight:700;">Pagamento confirmado</span>
                            </div>
                            <div class="row g-3" style="font-size:14px;">
                                <div class="col-12"><div style="color:#64748b;font-size:12px;">Comprador</div><strong>{{ $buyerName ?: 'Não informado' }}</strong></div>
                                <div class="col-6"><div style="color:#64748b;font-size:12px;">Telefone</div><strong>{{ $buyerPhone ?: 'Não informado' }}</strong></div>
                                <div class="col-6"><div style="color:#64748b;font-size:12px;">Data da venda</div><strong>{{ $soldAt?->format('d/m/Y H:i') ?? 'Não informada' }}</strong></div>
                                <div class="col-6"><div style="color:#64748b;font-size:12px;">Valor da mesa</div><strong>{{ \App\Support\BrazilianMoney::format($table->price()) }}</strong></div>
                                <div class="col-6"><div style="color:#64748b;font-size:12px;">Total do pedido</div><strong>{{ $soldPayment->formattedAmount() }}</strong></div>
                                @if($soldPayment->provider === 'pagbank')
                                    <div class="col-12">
                                        <div style="color:#64748b;font-size:12px;margin-bottom:5px;">Arquivos para homologação PagBank</div>
                                        @if(!empty($soldHomologation['request_path']) && !empty($soldHomologation['response_path']))
                                            <a href="{{ route('reports.payments.pagbank-homologation', [$soldPayment, 'request']) }}" class="btn-outline-erpro">Criação request</a>
                                            <a href="{{ route('reports.payments.pagbank-homologation', [$soldPayment, 'response']) }}" class="btn-outline-erpro">Criação response</a>
                                        @else
                                            <strong style="font-size:12px;color:#b45309;">Não capturado nesta cobrança</strong>
                                        @endif
                                        @if(!empty($soldHomologation['paid_webhook_request_path']) && !empty($soldHomologation['paid_webhook_response_path']))
                                            <div style="margin-top:7px;">
                                                <a href="{{ route('reports.payments.pagbank-homologation', [$soldPayment, 'paid-webhook-request']) }}" class="btn-outline-erpro">Webhook PAID request</a>
                                                <a href="{{ route('reports.payments.pagbank-homologation', [$soldPayment, 'paid-webhook-response']) }}" class="btn-outline-erpro">Webhook PAID response</a>
                                            </div>
                                        @else
                                            <div style="margin-top:7px;color:#64748b;font-size:12px;">Webhook PAID não capturado.</div>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </section>
                    @endif
                    <div class="row g-2">
                        <div class="col-6"><label>Número</label><input name="number" class="form-control-erpro" value="{{ $table->number }}"></div>
                        <div class="col-6"><label>Capacidade</label><input type="number" name="capacity" class="form-control-erpro" value="{{ $table->capacity }}"></div>
                        @foreach(['x','y','width','height','rotation'] as $field)
                            <div class="col-4"><label>{{ strtoupper($field) }}</label><input type="number" step="0.01" name="{{ $field }}" class="form-control-erpro" value="{{ $table->$field }}"></div>
                        @endforeach
                        <div class="col-4"><label>Formato</label><select name="shape" class="form-control-erpro"><option value="rectangle" @selected($table->shape==='rectangle')>Retângulo</option><option value="circle" @selected($table->shape==='circle')>Círculo</option></select></div>
                        <div class="col-4"><label>Ativa</label><select name="is_active" class="form-control-erpro"><option value="1" @selected($table->is_active)>Sim</option><option value="0" @selected(!$table->is_active)>Não</option></select></div>
                        <div class="col-4"><label>Bloqueada</label><select name="is_blocked" class="form-control-erpro"><option value="1" @selected($table->is_blocked)>Sim</option><option value="0" @selected(!$table->is_blocked)>Não</option></select></div>
                    </div>
                    @if(($activity[$table->id] ?? collect())->isNotEmpty())
                        <div style="margin-top:16px;font-size:12px;color:#64748b;"><strong>Últimas ações nesta mesa</strong>
                            @foreach(($activity[$table->id] ?? collect())->take(5) as $entry)
                                <div>{{ $entry->created_at->format('d/m/Y H:i') }} · {{ $entry->actor?->name ?? 'Usuário removido' }} · {{ $entry->action }}</div>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="modal-footer"><button class="btn-primary-erpro">Salvar</button></div>
            </form>
        </div>
    </div>
</div>
@endforeach</div>
<div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:12px;font-size:12px;">@foreach(['available'=>'Disponível','locked'=>'Em carrinho','awaiting_payment'=>'Aguardando pagamento','sold'=>'Vendida','blocked'=>'Bloqueada'] as $status=>$label)<span><i style="display:inline-block;width:10px;height:10px;background:{{ $colors[$status] ?? '#fff' }};border:1px solid #94a3b8;"></i> {{ $label }}</span>@endforeach</div>
</section>
@endforeach
@endsection
