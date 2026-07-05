@php
    $formatMoney = static fn (float $value): string => 'R$ ' . number_format($value, 2, ',', '.');
    $statusLabels = [
        'matched' => 'Valor bateu',
        'overpaid' => 'Pago a maior',
        'divergent' => 'Divergente para revisar',
        'missing_payment' => 'Sem pagamento OCR',
        'no_items' => 'Sem itens',
    ];
    $filtersApplied = collect([
        'contexto' => $filters['context'] ?: 'Todos',
        'status' => $filters['status'] ?: 'Todos',
        'departamento' => $filters['department_id'] ?: 'Todos',
        'direcao' => $filters['direction'] ?: 'Todas',
        'tipo_anexo' => $filters['attachment_type'] ?: 'Todos',
        'status_ocr' => $filters['ocr_status'] ?: 'Todos',
        'de' => $filters['date_from'] ?: '-',
        'ate' => $filters['date_to'] ?: '-',
        'com_anexo_recebido' => $filters['has_inbound_attachment'] ? 'Sim' : 'Nao',
        'provavel_comprovante_pix' => $filters['pix_receipt'] ? 'Sim' : 'Nao',
        'com_itens_vendidos' => $filters['has_sale_items'] ? 'Sim' : 'Nao',
    ])->map(fn ($value, $key) => $key . ': ' . $value)->implode(' | ');
@endphp
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
</head>
<body>
    <table border="1">
        <tr>
            <th colspan="2">Exportacao completa da busca por contexto</th>
        </tr>
        <tr>
            <td>Gerado em</td>
            <td>{{ $generatedAt->format('d/m/Y H:i:s') }}</td>
        </tr>
        <tr>
            <td>Filtros</td>
            <td>{{ $filtersApplied }}</td>
        </tr>
        <tr>
            <td>Total de conversas</td>
            <td>{{ $contextReport['totals']['conversations'] }}</td>
        </tr>
        <tr>
            <td>Conversas com itens</td>
            <td>{{ $contextReport['totals']['conversations_with_items'] }}</td>
        </tr>
        <tr>
            <td>Anexos recebidos</td>
            <td>{{ $contextReport['totals']['attachments'] }}</td>
        </tr>
        <tr>
            <td>OCR concluido</td>
            <td>{{ $contextReport['totals']['ocr_completed'] }}</td>
        </tr>
        <tr>
            <td>Comprovantes identificados</td>
            <td>{{ $contextReport['totals']['receipts'] }}</td>
        </tr>
        <tr>
            <td>Valor OCR identificado</td>
            <td>{{ $formatMoney((float) $contextReport['totals']['amount']) }}</td>
        </tr>
        <tr>
            <td>Itens totais</td>
            <td>
                @if(empty($contextReport['totals']['items']))
                    Nenhum
                @else
                    {{ collect($contextReport['totals']['items'])->map(fn ($quantity, $item) => $item . ': ' . $quantity)->implode(' | ') }}
                @endif
            </td>
        </tr>
    </table>

    <br>

    <table border="1">
        <thead>
            <tr>
                <th>Atendimento ID</th>
                <th>Cliente</th>
                <th>Telefone</th>
                <th>Departamento</th>
                <th>Status</th>
                <th>Ultima atividade</th>
                <th>Fonte do contexto</th>
                <th>Trecho localizado</th>
                <th>Itens consolidados</th>
                <th>Origem da analise</th>
                <th>Compras cronologicas</th>
                <th>Evidencias</th>
                <th>Mesas</th>
                <th>Cadeiras</th>
                <th>Bingoes</th>
                <th>Valor esperado</th>
                <th>Pago OCR</th>
                <th>Diferenca</th>
                <th>Status pagamento</th>
                <th>Qtd anexos</th>
                <th>Qtd OCR concluido</th>
                <th>Qtd comprovantes</th>
                <th>Pagadores</th>
                <th>Transacoes</th>
            </tr>
        </thead>
        <tbody>
            @foreach($contextReport['rows'] as $row)
                @php($conversation = $row['conversation'])
                @php($match = $matchSummaries[$conversation->id] ?? ['source' => 'Atendimento', 'text' => '-', 'meta' => null])
                @php($sale = $saleSummaries[$conversation->id] ?? ['summary' => '', 'evidence' => [], 'purchases' => [], 'source' => 'rules', 'items' => []])
                <tr>
                    <td>{{ $conversation->id }}</td>
                    <td>{{ $conversation->origin === 'internal_portal' ? ($conversation->requesterUser?->name ?? ($conversation->metadata['requester_name'] ?? 'Nao identificado')) : ($conversation->contact?->name ?: 'Sem nome') }}</td>
                    <td>{{ $conversation->origin === 'internal_portal' ? '-' : ($conversation->contact?->phone ?: '-') }}</td>
                    <td>{{ $conversation->currentDepartment?->name ?? '-' }}</td>
                    <td>{{ \App\Models\Conversation::statusLabel($conversation->status) }}</td>
                    <td>{{ $conversation->last_message_at?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>{{ $match['source'] ?? 'Atendimento' }}</td>
                    <td>{{ $match['text'] ?? '-' }}@if(! empty($match['meta'])) | {{ $match['meta'] }}@endif</td>
                    <td>{{ $sale['summary'] !== '' ? $sale['summary'] : '-' }}</td>
                    <td>{{ ($sale['source'] ?? 'rules') === 'ai' ? 'IA' : 'Regras' }}</td>
                    <td>
                        @if(! empty($sale['purchases']))
                            {{ collect($sale['purchases'])->map(fn ($purchase) => ($purchase['label'] ?? 'Compra') . ': ' . ($purchase['summary'] ?? '-'))->implode(' | ') }}
                        @else
                            -
                        @endif
                    </td>
                    <td>{{ ! empty($sale['evidence']) ? implode(' | ', $sale['evidence']) : '-' }}</td>
                    <td>{{ $sale['items']['mesa'] ?? 0 }}</td>
                    <td>{{ $sale['items']['cadeira'] ?? 0 }}</td>
                    <td>{{ $sale['items']['bingao'] ?? 0 }}</td>
                    <td>{{ $formatMoney((float) $row['expected_amount']) }}</td>
                    <td>{{ $formatMoney((float) $row['amount']) }}</td>
                    <td>{{ $formatMoney((float) $row['difference']) }}</td>
                    <td>{{ $statusLabels[$row['payment_status']] ?? $row['payment_status'] }}</td>
                    <td>{{ $row['attachments']->count() }}</td>
                    <td>{{ $row['ocr_completed_count'] }}</td>
                    <td>{{ $row['receipt_count'] }}</td>
                    <td>{{ ! empty($row['payer_names']) ? implode(', ', $row['payer_names']) : '-' }}</td>
                    <td>{{ ! empty($row['transaction_ids']) ? implode(', ', $row['transaction_ids']) : '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
