<html>
<head>
    <meta charset="utf-8">
    <style>
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #999; padding: 6px; font-size: 12px; }
        th { background: #efefef; font-weight: bold; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td colspan="12"><strong>{{ $organization->name }}</strong></td>
        </tr>
        <tr>
            <td colspan="12">Relatorio financeiro exportado em {{ $generatedAt->format('d/m/Y H:i') }}</td>
        </tr>
        <tr>
            <td colspan="12">Periodo informado: {{ $dateFrom !== '' ? $dateFrom : '-' }} ate {{ $dateTo !== '' ? $dateTo : '-' }} | Base de data: {{ $paymentDateField }}</td>
        </tr>
    </table>

    <br>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Provider</th>
                <th>Status</th>
                <th>Departamento</th>
                <th>Produto</th>
                <th>Quantidade</th>
                <th>Valor unitario</th>
                <th>Valor total</th>
                <th>Pagador</th>
                <th>Email</th>
                <th>CPF</th>
                <th>Telefone</th>
                <th>Referencia</th>
                <th>Codigo da transacao</th>
                <th>Conversa</th>
                <th>Criado por</th>
                <th>Criada em</th>
                <th>Paga em</th>
                <th>Expira em</th>
            </tr>
        </thead>
        <tbody>
            @foreach($payments as $payment)
                @php($payer = $payment->payer_snapshot ?? [])
                <tr>
                    <td>{{ $payment->id }}</td>
                    <td>{{ \Illuminate\Support\Str::headline($payment->provider) }}</td>
                    <td>{{ \App\Models\ConversationPayment::statusLabel($payment->status) }}</td>
                    <td>{{ $payment->department?->name ?? '-' }}</td>
                    <td>{{ $payment->product_name ?: ($payment->product?->name ?? '-') }}</td>
                    <td>{{ $payment->quantity }}</td>
                    <td>{{ $payment->formattedUnitAmount() }}</td>
                    <td>{{ $payment->formattedAmount() }}</td>
                    <td>{{ $payer['name'] ?? $payment->conversation?->contact?->name ?? '-' }}</td>
                    <td>{{ $payer['email'] ?? $payment->conversation?->contact?->email ?? '-' }}</td>
                    <td>{{ $payer['tax_id'] ?? '-' }}</td>
                    <td>{{ $payer['cellphone'] ?? $payment->conversation?->contact?->phone ?? '-' }}</td>
                    <td>{{ $payment->external_reference ?? '-' }}</td>
                    <td>{{ $payment->provider_payment_id ?? '-' }}</td>
                    <td>{{ $payment->conversation_id ? ('#' . $payment->conversation_id) : '-' }}</td>
                    <td>{{ $payment->createdBy?->name ?? '-' }}</td>
                    <td>{{ $payment->created_at?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>{{ $payment->paid_at?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>{{ $payment->expires_at?->format('d/m/Y H:i') ?? '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
