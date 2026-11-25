@extends('layouts.painel')
@section('title', 'Venda manual — '.$event->name)
@section('content')
<div class="page-header"><div><h1>{{ $event->name }}</h1><p>Venda manual de mesas · {{ $event->starts_at->format('d/m/Y H:i') }}</p></div><a class="btn-outline-erpro" href="{{ route('events.sales.index') }}">Voltar</a></div>
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="erpro-card" style="padding:18px;margin-bottom:16px;">Registre a venda somente depois de conferir o recebimento. O valor é calculado pelo preço cadastrado da mesa. A operação fica vinculada ao usuário conectado.</div>
@foreach($event->sectors as $sector)
<section class="erpro-card" style="padding:20px;margin-bottom:18px;"><h2 style="font-size:18px;">{{ $sector->name }} · {{ $sector->formattedPrice() }}</h2>
<div class="table-responsive"><table class="table"><thead><tr><th>Mesa</th><th>Valor</th><th>Situação</th><th>Histórico</th><th>Ação</th></tr></thead><tbody>
@foreach($sector->tables as $table)
@php
    $sale = $table->manualSale;
    $paymentLabels = ['cash' => 'Dinheiro', 'external_pix' => 'Pix externo', 'card_terminal' => 'Maquininha'];
    $locked = $table->locks->isNotEmpty();
    $status = $table->sold_payment_id || $sale ? 'Vendida' : ($table->is_blocked ? 'Bloqueada' : ($locked ? 'Reservada' : ($table->is_active ? 'Disponível' : 'Inativa')));
    $canSell = $event->salesAreOpen() && $status === 'Disponível';
@endphp
<tr>
    <td><strong>{{ $table->number }}</strong></td><td>{{ \App\Support\BrazilianMoney::format($table->price()) }}</td><td>{{ $status }}</td>
    <td>
        @if($sale)<div>Vendida por {{ $sale->seller?->name ?? 'Usuário removido' }} em {{ $sale->sold_at->format('d/m/Y H:i') }}<br>Comprador: {{ $sale->buyer_name }} · {{ $paymentLabels[$sale->payment_method] ?? $sale->payment_method }}</div>@endif
        @foreach(($activity[$table->id] ?? collect())->take(5) as $entry)<div style="font-size:12px;color:#64748b;">{{ $entry->created_at->format('d/m/Y H:i') }} · {{ $entry->actor?->name ?? 'Usuário removido' }} · {{ $entry->action }}</div>@endforeach
    </td>
    <td>
        @if($canSell)
        <details><summary class="btn-outline-erpro" style="cursor:pointer;">Registrar venda</summary>
            <form method="POST" action="{{ route('events.sales.store', [$event, $table]) }}" style="min-width:280px;margin-top:10px;display:grid;gap:8px;">@csrf
                <label>Departamento<select name="department_id" class="form-control-erpro" required>@foreach($departments as $department)<option value="{{ $department->id }}">{{ $department->name }}</option>@endforeach</select></label>
                <label>Comprador<input name="buyer_name" class="form-control-erpro" required maxlength="255"></label>
                <label>Telefone (opcional)<input name="buyer_phone" class="form-control-erpro" maxlength="30"></label>
                <label>Pagamento<select name="payment_method" class="form-control-erpro" required><option value="cash">Dinheiro</option><option value="external_pix">Pix recebido fora do sistema</option><option value="card_terminal">Maquininha de cartão</option></select></label>
                <label>Comprovante ou referência (obrigatório para Pix/maquininha)<input name="payment_reference" class="form-control-erpro" maxlength="100"></label>
                <label>Observações (opcional)<textarea name="notes" class="form-control-erpro" maxlength="1000"></textarea></label>
                <label><input type="checkbox" name="payment_received" value="1" required> Confirmo que o pagamento foi recebido e conferido.</label>
                <button type="submit" class="btn-primary-erpro" data-swal-confirm="true" data-swal-title="Confirmar venda manual?" data-swal-text="A mesa será marcada como vendida e a operação será registrada no histórico.">Registrar</button>
            </form>
        </details>
        @endif
    </td>
</tr>
@endforeach
</tbody></table></div></section>
@endforeach
@endsection
