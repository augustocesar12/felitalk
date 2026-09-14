@extends('layouts.painel')
@section('title', 'Busca inteligente')

@section('content')
@php
    $formatMoney = static fn (float $value): string => 'R$ ' . number_format($value, 2, ',', '.');
    $itemLabels = [
        'mesa' => 'Mesas',
        'cadeira' => 'Cadeiras',
        'bingao' => 'Bingoes/cartelas',
    ];
    $paymentStatusLabels = [
        'matched' => ['label' => 'Valor bateu', 'class' => 'badge-green'],
        'overpaid' => ['label' => 'Pago a maior', 'class' => 'badge-yellow'],
        'divergent' => ['label' => 'Divergente para revisar', 'class' => 'badge-red'],
        'missing_payment' => ['label' => 'Sem pagamento OCR', 'class' => 'badge-gray'],
        'no_items' => ['label' => 'Sem itens', 'class' => 'badge-gray'],
    ];
@endphp

<div class="page-header">
    <span class="visually-hidden">Busca por Contexto</span>
    <div>
        <h1>Busca inteligente</h1>
    <p>Localize atendimentos pelo historico de mensagens, textos extraidos por OCR e transcricoes de audio.</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="{{ route('admin.conversation-context-search.export-xls', request()->query()) }}" class="btn-primary-erpro">
            <i class="bi bi-file-earmark-excel"></i> Gerar XLS completo
        </a>
        <button
            type="button"
            class="btn-primary-erpro"
            id="start-sale-analysis-btn"
            data-start-url="{{ route('admin.conversation-context-search.sale-analysis-batches.store') }}"
            data-status-url-template="{{ route('admin.conversation-context-search.sale-analysis-batches.show', ['batchKey' => '__BATCH__']) }}"
            @disabled(! $ocrReady)
        >
            <i class="bi bi-stars"></i> Reanalisar vendas por IA
        </button>
        <button
            type="button"
            class="btn-primary-erpro"
            id="start-ocr-queue-btn"
            data-start-url="{{ route('admin.conversation-context-search.ocr-batches.store') }}"
            data-status-url-template="{{ route('admin.conversation-context-search.ocr-batches.show', ['batchKey' => '__BATCH__']) }}"
            data-limit="200"
            @disabled(! $ocrReady)
        >
            <i class="bi bi-cpu"></i> Processar OCR pendente
        </button>
        <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
            <i class="bi bi-arrow-left"></i> Central WhatsApp
        </a>
    </div>
</div>

<div class="erpro-card" style="margin-bottom:18px;padding:14px 18px;">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;">
        <div>
            <strong style="display:block;font-size:14px;color:#0f172a;">Fila OCR</strong>
            <div style="font-size:12.5px;color:#64748b;margin-top:4px;">
                Worker recomendado no servidor:
                <code>php artisan queue:work rabbitmq --queue=default --tries=2 --timeout=120</code>
            </div>
            <div style="font-size:12.5px;color:#64748b;margin-top:4px;">
                Enfileirar manualmente pelo terminal:
                <code>php artisan attachments:queue-ocr --limit=500</code>
            </div>
        </div>
        <div id="ocr-queue-status" style="font-size:12.5px;color:#64748b;">Aguardando acionamento.</div>
    </div>
</div>

<div class="erpro-card" style="margin-bottom:18px;padding:14px 18px;">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;">
        <div>
            <strong style="display:block;font-size:14px;color:#0f172a;">Fila de analise de vendas por IA</strong>
            <div style="font-size:12.5px;color:#64748b;margin-top:4px;">
                Usa o mesmo worker da fila para ler o contexto completo dos atendimentos filtrados e atualizar o cache de vendas.
            </div>
        </div>
        <div id="sale-analysis-status" style="font-size:12.5px;color:#64748b;">Aguardando acionamento.</div>
    </div>
</div>

<div class="stats-grid" style="margin-bottom:18px;">
    <div class="stat-card compact">
        <span class="stat-label">Total de conversas no filtro</span>
        <strong class="stat-value">{{ $conversations->total() }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Total elegivel no filtro</span>
        <strong class="stat-value">{{ $eligibleContextReportTotals['totals']['conversations'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Atendimentos na pagina</span>
        <strong class="stat-value">{{ $pageContextReport['totals']['conversations'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Atendimentos com itens no filtro</span>
        <strong class="stat-value">{{ $contextReportTotals['totals']['conversations_with_items'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Anexos com OCR concluido no filtro</span>
        <strong class="stat-value">{{ $contextReportTotals['totals']['ocr_completed'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Comprovantes identificados no filtro</span>
        <strong class="stat-value">{{ $contextReportTotals['totals']['receipts'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Valor OCR identificado no filtro</span>
        <strong class="stat-value" style="font-size:24px;">{{ $formatMoney($contextReportTotals['totals']['amount']) }}</strong>
    </div>
</div>

<div style="margin:-6px 0 18px 0;font-size:12.5px;color:#64748b;">
    {{ $contextReportTotals['totals']['attachments'] }} anexo(s) recebidos no total dos atendimentos filtrados. O primeiro card continua mostrando a janela atual; os demais cards mostram o total do filtro.
</div>

<div class="erpro-card" style="margin-bottom:18px;padding:14px 18px;">
    <strong style="display:block;font-size:14px;color:#0f172a;">O que e considerado elegivel</strong>
    <div style="font-size:12.5px;color:#64748b;margin-top:6px;">
        Elegivel aqui significa: todo atendimento da sua organizacao que entrou no filtro atual e possui pelo menos um item vendido identificado ou pelo menos um comprovante OCR identificado. Se voce filtrar por contexto, datas, departamento, OCR, anexo ou itens vendidos, o acumulado considera todos os atendimentos que bateram nesses criterios, e nao apenas os 20 da pagina. Sem filtro, elegivel passa a ser todo atendimento da organizacao que tenha venda identificada ou comprovante OCR.
    </div>
</div>

<div class="stats-grid" style="margin-bottom:18px;">
    @if(($eligibleContextReportTotals['totals']['payment_statuses']['matched'] ?? 0) > 0)
    <div class="stat-card compact">
        <span class="stat-label">Valor bateu no filtro</span>
        <strong class="stat-value">{{ $eligibleContextReportTotals['totals']['payment_statuses']['matched'] ?? 0 }}</strong>
    </div>
    @endif
    @if(($eligibleContextReportTotals['totals']['payment_statuses']['overpaid'] ?? 0) > 0)
    <div class="stat-card compact">
        <span class="stat-label">Pago a maior no filtro</span>
        <strong class="stat-value">{{ $eligibleContextReportTotals['totals']['payment_statuses']['overpaid'] ?? 0 }}</strong>
    </div>
    @endif
    @if(($eligibleContextReportTotals['totals']['payment_statuses']['divergent'] ?? 0) > 0)
    <div class="stat-card compact">
        <span class="stat-label">Divergente para revisar</span>
        <strong class="stat-value">{{ $eligibleContextReportTotals['totals']['payment_statuses']['divergent'] ?? 0 }}</strong>
    </div>
    @endif
    @if(($eligibleContextReportTotals['totals']['payment_statuses']['missing_payment'] ?? 0) > 0)
    <div class="stat-card compact">
        <span class="stat-label">Sem pagamento OCR</span>
        <strong class="stat-value">{{ $eligibleContextReportTotals['totals']['payment_statuses']['missing_payment'] ?? 0 }}</strong>
    </div>
    @endif
</div>

<div class="erpro-card" style="margin-bottom:18px;padding:16px 18px;">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <strong style="font-size:14px;color:#0f172a;">Acumulado de todos os atendimentos elegiveis</strong>
            <div style="font-size:12px;color:#64748b;margin-top:4px;">Esta separacao usa o total do filtro inteiro, nao a janela da pagina.</div>
        </div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin-top:14px;">
        @foreach(['matched', 'overpaid', 'divergent', 'missing_payment'] as $statusKey)
            @php($statusMeta = $paymentStatusLabels[$statusKey])
            @php($statusTotals = $eligibleContextReportTotals['totals']['payment_status_amounts'][$statusKey] ?? ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0])
            @continue(($statusTotals['count'] ?? 0) === 0)
            <div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;min-height:172px;">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
                    <span class="badge-erpro {{ $statusMeta['class'] }}">{{ $statusMeta['label'] }}</span>
                    <strong style="font-size:18px;color:#0f172a;">{{ $statusTotals['count'] }}</strong>
                </div>
                <div style="display:flex;flex-direction:column;gap:6px;font-size:12.5px;color:#334155;">
                    <div><strong>Esperado total:</strong> {{ $formatMoney((float) $statusTotals['expected_amount']) }}</div>
                    <div><strong>Pago OCR total:</strong> {{ $formatMoney((float) $statusTotals['paid_amount']) }}</div>
                    <div><strong>Diferenca total:</strong> {{ $formatMoney((float) $statusTotals['difference_amount']) }}</div>
                </div>
                @php($eligibleRows = $eligibleContextReportTotals['rows_by_status'][$statusKey] ?? [])
                @if(! empty($eligibleRows))
                    <div style="margin-top:10px;display:flex;flex-direction:column;gap:6px;">
                        @foreach(array_slice($eligibleRows, 0, 3) as $row)
                            @php($conversation = $row['conversation'])
                            <div style="font-size:12px;color:#64748b;">
                                #{{ $conversation->id }} - {{ $conversation->contact?->name ?: $conversation->requesterUser?->name ?: 'Sem nome' }}
                            </div>
                        @endforeach
                        @if(count($eligibleRows) > 3)
                            <div style="font-size:12px;color:#94a3b8;">+{{ count($eligibleRows) - 3 }} atendimento(s) elegiveis nesta faixa</div>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
</div>

@if(! empty($contextReportTotals['totals']['items']))
    <div class="erpro-card" style="margin-bottom:18px;padding:16px 18px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <strong style="font-size:14px;color:#0f172a;">Itens identificados nas mensagens dos clientes no filtro</strong>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                @foreach($contextReportTotals['totals']['items'] as $key => $quantity)
                    <span class="badge-erpro badge-green">{{ $quantity }} {{ $itemLabels[$key] ?? $key }}</span>
                @endforeach
            </div>
        </div>
    </div>
@endif

@if(! $ocrReady)
    <div class="alert-erpro alert-warning-erpro">
        <i class="bi bi-exclamation-triangle-fill"></i>
        <div>
            OCR automatico esta {{ $ocrEnabled ? 'sem chave configurada' : 'desativado' }}. A busca por mensagens e anexos continua funcionando; para ler novos comprovantes, configure OPENAI_API_KEY e OPENAI_OCR_ENABLED=true.
        </div>
    </div>
@endif

<div class="erpro-card filters-card-erpro" style="margin-bottom:18px;">
    <form method="GET" action="{{ route('admin.conversation-context-search.index') }}" id="context-search-filters-form">
        <div class="filters-grid-erpro">
            <div>
                <label class="form-label-erpro">Contexto</label>
                <input type="text" name="context" value="{{ $filters['context'] }}" class="form-control-erpro" placeholder="Ex.: pix, chave, comprovante, valor ou nome">
            </div>
            <div>
                <label class="form-label-erpro">Status</label>
                <select name="status" class="form-select-erpro">
                    <option value="">Todos</option>
                    @foreach(\App\Models\Conversation::statusOptions() as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label-erpro">Departamento</label>
                <select name="department_id" class="form-select-erpro">
                    <option value="">Todos</option>
                    @foreach($departments as $department)
                        <option value="{{ $department->id }}" @selected($filters['department_id'] === (string) $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label-erpro">Direcao da mensagem</label>
                <select name="direction" class="form-select-erpro">
                    <option value="">Todas</option>
                    <option value="inbound" @selected($filters['direction'] === 'inbound')>Cliente</option>
                    <option value="outbound" @selected($filters['direction'] === 'outbound')>Atendente / sistema</option>
                </select>
            </div>
            <div>
                <label class="form-label-erpro">Tipo de anexo recebido</label>
                <select name="attachment_type" class="form-select-erpro">
                    <option value="">Todos</option>
                    <option value="image" @selected($filters['attachment_type'] === 'image')>Imagem</option>
                    <option value="document" @selected($filters['attachment_type'] === 'document')>Documento</option>
                    <option value="audio" @selected($filters['attachment_type'] === 'audio')>Audio</option>
                    <option value="video" @selected($filters['attachment_type'] === 'video')>Video</option>
                </select>
            </div>
            <div>
                <label class="form-label-erpro">Status OCR</label>
                <select name="ocr_status" class="form-select-erpro">
                    <option value="">Todos</option>
                    <option value="completed" @selected($filters['ocr_status'] === 'completed')>Processado</option>
                    <option value="pending" @selected($filters['ocr_status'] === 'pending')>Pendente</option>
                    <option value="processing" @selected($filters['ocr_status'] === 'processing')>Processando</option>
                    <option value="failed" @selected($filters['ocr_status'] === 'failed')>Falhou</option>
                    <option value="skipped" @selected($filters['ocr_status'] === 'skipped')>Ignorado</option>
                </select>
            </div>
            <div>
                <label class="form-label-erpro">De</label>
                <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="form-control-erpro">
            </div>
            <div>
                <label class="form-label-erpro">Ate</label>
                <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="form-control-erpro">
            </div>
        </div>

        <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:14px;">
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;color:#475569;">
                <input type="checkbox" name="has_inbound_attachment" value="1" @checked($filters['has_inbound_attachment'])>
                Somente com anexo recebido
            </label>
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;color:#475569;">
                <input type="checkbox" name="pix_receipt" value="1" @checked($filters['pix_receipt'])>
                Provavel comprovante Pix pelo OCR
            </label>
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;color:#475569;">
                <input type="checkbox" name="has_sale_items" value="1" @checked($filters['has_sale_items'])>
                Com itens vendidos identificados
            </label>
        </div>

        <div class="filters-actions-erpro">
            <a href="{{ route('admin.conversation-context-search.export-xls', request()->query()) }}" class="btn-outline-erpro">
                <i class="bi bi-file-earmark-excel"></i> Exportar XLS
            </a>
            <a href="{{ route('admin.conversation-context-search.index') }}" class="btn-outline-erpro">
                <i class="bi bi-arrow-counterclockwise"></i> Limpar
            </a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-search"></i> Buscar contexto
            </button>
        </div>
    </form>
</div>

<div class="erpro-card" style="margin-bottom:18px;padding:16px 18px;">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <strong style="font-size:14px;color:#0f172a;">Amostra da pagina atual por conciliacao</strong>
            <div style="font-size:12px;color:#64748b;margin-top:4px;">Este quadro continua mostrando apenas a pagina aberta, como amostra rapida de navegacao.</div>
        </div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-top:14px;">
        @foreach(['matched', 'overpaid', 'divergent', 'missing_payment'] as $statusKey)
            @php($rowsByStatus = $pageContextReport['rows_by_status'][$statusKey] ?? [])
            @continue(empty($rowsByStatus))
            @php($statusMeta = $paymentStatusLabels[$statusKey])
            <div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;min-height:160px;">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
                    <span class="badge-erpro {{ $statusMeta['class'] }}">{{ $statusMeta['label'] }}</span>
                    <strong style="font-size:18px;color:#0f172a;">{{ count($rowsByStatus) }}</strong>
                </div>
                @if(empty($rowsByStatus))
                    <div style="font-size:12px;color:#94a3b8;">Nenhum atendimento nesta pagina.</div>
                @else
                    <div style="display:flex;flex-direction:column;gap:8px;">
                        @foreach(array_slice($rowsByStatus, 0, 5) as $row)
                            @php($conversation = $row['conversation'])
                            <div style="font-size:12.5px;color:#334155;">
                                <strong style="display:block;">{{ $conversation->contact?->name ?: $conversation->requesterUser?->name ?: 'Sem nome' }}</strong>
                                <div>{{ $row['sale']['summary'] !== '' ? $row['sale']['summary'] : 'Sem itens consolidados' }}</div>
                                <div style="color:#64748b;">Esperado {{ $formatMoney((float) $row['expected_amount']) }} | OCR {{ $formatMoney((float) $row['amount']) }}</div>
                                <a href="{{ route('conversations.show', $conversation) }}" style="font-size:12px;">Atendimento #{{ $conversation->id }}</a>
                            </div>
                        @endforeach
                        @if(count($rowsByStatus) > 5)
                            <div style="font-size:12px;color:#64748b;">+{{ count($rowsByStatus) - 5 }} atendimento(s) nesta faixa na pagina</div>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
</div>

<div class="erpro-card table-responsive-erpro" style="margin-bottom:18px;">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
        <div>
            <strong>Relatorio da pagina</strong>
            <div style="font-size:12px;color:#64748b;">Resumo calculado sobre os atendimentos exibidos nesta pagina, separando anexos recebidos, OCR concluido e comprovantes realmente identificados.</div>
        </div>
    </div>

    @if(empty($pageContextReport['rows']))
        <div style="padding:20px;text-align:center;color:#94a3b8;">Nenhum dado para resumir.</div>
    @else
        <table class="table-erpro">
            <thead>
                <tr>
                    <th>Cliente</th>
                    <th>Itens</th>
                    <th>Esperado x pago</th>
                    <th>Status</th>
                    <th>Pagador / transacao</th>
                    <th>Anexos</th>
                </tr>
            </thead>
            <tbody>
                @foreach($pageContextReport['rows'] as $row)
                    @php($conversation = $row['conversation'])
                    <tr>
                        <td>
                            <strong>{{ $conversation->contact?->name ?: $conversation->requesterUser?->name ?: 'Sem nome' }}</strong>
                            <div style="font-size:12px;color:#64748b;margin-top:4px;">{{ $conversation->contact?->phone ?: '-' }}</div>
                            <a href="{{ route('conversations.show', $conversation) }}" style="font-size:12px;">Atendimento #{{ $conversation->id }}</a>
                        </td>
                        <td>
                            @if($row['sale']['summary'] !== '')
                                <span class="badge-erpro badge-green">{{ $row['sale']['summary'] }}</span>
                                <div style="font-size:11.5px;color:#94a3b8;margin-top:5px;">
                                    {{ ($row['sale']['source'] ?? 'rules') === 'ai' ? 'Contexto por IA' : 'Leitura por regras' }}
                                </div>
                                @if(! empty($row['sale']['purchases']))
                                    <div style="margin-top:8px;display:flex;flex-direction:column;gap:6px;">
                                        @foreach($row['sale']['purchases'] as $purchase)
                                            <div style="font-size:12px;color:#475569;">
                                                <strong>{{ $purchase['label'] }}:</strong> {{ $purchase['summary'] }}
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            @else
                                <span style="color:#cbd5e1;">-</span>
                            @endif
                        </td>
                        <td>
                            <div style="font-size:12.5px;color:#64748b;">Esperado</div>
                            <strong>{{ $formatMoney((float) $row['expected_amount']) }}</strong>
                            <div style="font-size:12.5px;color:#64748b;margin-top:6px;">Pago OCR</div>
                            <strong>{{ $formatMoney((float) $row['amount']) }}</strong>
                            <div style="font-size:12px;color:#64748b;">{{ $row['receipt_count'] }} comprovante(s)</div>
                        </td>
                        <td>
                            @php($status = $paymentStatusLabels[$row['payment_status']] ?? $paymentStatusLabels['no_items'])
                            <span class="badge-erpro {{ $status['class'] }}">{{ $status['label'] }}</span>
                            @if(abs((float) $row['difference']) > 0.01)
                                <div style="font-size:12px;color:#64748b;margin-top:6px;">
                                    Diferença: {{ $formatMoney((float) $row['difference']) }}
                                </div>
                            @endif
                        </td>
                        <td>
                            @if(! empty($row['payer_names']))
                                <div style="font-size:12.5px;color:#334155;">{{ implode(', ', array_slice($row['payer_names'], 0, 2)) }}</div>
                            @endif
                            @if(! empty($row['transaction_ids']))
                                <div style="font-size:11.5px;color:#94a3b8;margin-top:4px;">{{ implode(', ', array_slice($row['transaction_ids'], 0, 2)) }}</div>
                            @endif
                            @if(empty($row['payer_names']) && empty($row['transaction_ids']))
                                <span style="color:#cbd5e1;">-</span>
                            @endif
                        </td>
                        <td>
                            @if($row['attachments']->isNotEmpty())
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    @foreach($row['attachments']->take(4) as $attachment)
                                        <a href="{{ route('conversations.attachments.show', [$conversation, $attachment]) }}" class="btn-outline-erpro" target="_blank" rel="noopener noreferrer" style="padding:6px 8px;font-size:12px;">
                                            <i class="bi bi-paperclip"></i> {{ \Illuminate\Support\Str::limit($attachment->display_name, 18) }}
                                        </a>
                                    @endforeach
                                </div>
                            @else
                                <span style="color:#cbd5e1;">-</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>

<div class="erpro-card table-responsive-erpro">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
        <div>
            <strong>{{ $conversations->total() }}</strong>
            <span style="color:#64748b;font-size:13px;">atendimento(s) encontrado(s)</span>
        </div>
        <span class="badge-erpro {{ $ocrReady ? 'badge-green' : 'badge-yellow' }}">
            OCR {{ $ocrReady ? 'pronto' : 'inativo' }}
        </span>
    </div>

    @if($conversations->isEmpty())
        <div style="text-align:center;padding:42px 0;color:#9ca3af;">
            <i class="bi bi-search" style="font-size:32px;display:block;margin-bottom:12px;opacity:.5;"></i>
            <p style="font-size:14px;">Nenhum atendimento encontrado para os filtros informados.</p>
        </div>
    @else
        <table class="table-erpro">
            <thead>
                <tr>
                    <th>Atendimento</th>
                    <th>Contexto encontrado</th>
                    <th>Itens identificados</th>
                    <th>Anexos recebidos</th>
                    <th>Departamento</th>
                    <th>Status</th>
                    <th>Ultima atividade</th>
                    <th class="no-sort">Acoes</th>
                </tr>
            </thead>
            <tbody>
                @foreach($conversations as $conversation)
                    @php($match = $matchSummaries[$conversation->id] ?? null)
                    @php($sale = $saleSummaries[$conversation->id] ?? ['summary' => '', 'evidence' => []])
                    <tr>
                        <td>
                            <strong>{{ $conversation->origin === 'internal_portal' ? ($conversation->internalReferenceCode() . ' - ' . ($conversation->subject ?: 'Solicitacao interna')) : ($conversation->contact?->name ?: 'Contato sem nome') }}</strong>
                            <div style="font-size:12px;color:#64748b;margin-top:4px;">
                                {{ $conversation->origin === 'internal_portal' ? ($conversation->requesterUser?->name ?? ($conversation->metadata['requester_name'] ?? 'Nao identificado')) : ($conversation->contact?->phone ?: '-') }}
                            </div>
                        </td>
                        <td>
                            <span class="badge-erpro badge-blue">{{ $match['source'] ?? 'Atendimento' }}</span>
                            <div style="margin-top:7px;color:#334155;">{{ $match['text'] ?? '-' }}</div>
                            @if(! empty($match['meta']))
                                <div style="font-size:12px;color:#94a3b8;margin-top:4px;">{{ $match['meta'] }}</div>
                            @endif
                        </td>
                        <td>
                            @if($sale['summary'] !== '')
                                <span class="badge-erpro badge-green">{{ $sale['summary'] }}</span>
                                <div style="font-size:11.5px;color:#94a3b8;margin-top:5px;">
                                    {{ ($sale['source'] ?? 'rules') === 'ai' ? 'Contexto por IA' : 'Leitura por regras' }}
                                </div>
                                @if(! empty($sale['purchases']))
                                    <div style="margin-top:8px;display:flex;flex-direction:column;gap:6px;">
                                        @foreach($sale['purchases'] as $purchase)
                                            <div style="font-size:12px;color:#475569;">
                                                <strong>{{ $purchase['label'] }}:</strong> {{ $purchase['summary'] }}
                                                @if(! empty($purchase['evidence']))
                                                    <div style="font-size:11.5px;color:#94a3b8;margin-top:2px;">
                                                        {{ $purchase['evidence'][array_key_last($purchase['evidence'])] }}
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                @if(! empty($sale['evidence']))
                                    <div style="font-size:12px;color:#64748b;margin-top:7px;">
                                        {{ $sale['evidence'][array_key_last($sale['evidence'])] }}
                                    </div>
                                @endif
                            @else
                                <span style="color:#cbd5e1;">-</span>
                            @endif
                        </td>
                        <td>
                            @if($conversation->attachments->isNotEmpty())
                                <div style="display:flex;flex-direction:column;gap:8px;">
                                    @foreach($conversation->attachments->take(5) as $attachment)
                                        <div style="display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;align-items:center;">
                                            <div style="min-width:0;">
                                                <strong style="display:block;font-size:12.5px;color:#334155;">{{ $attachment->display_name }}</strong>
                                                <span style="display:block;font-size:11.5px;color:#94a3b8;">
                                                    {{ \App\Models\ConversationMessage::typeLabel($attachment->media_type) }}
                                                    @if($attachment->ocrResult?->status)
                                                        - OCR: {{ $attachment->ocrResult->status }}
                                                    @endif
                                                </span>
                                            </div>
                                            <div style="display:flex;gap:6px;">
                                                <a href="{{ route('conversations.attachments.show', [$conversation, $attachment]) }}" class="btn-outline-erpro" target="_blank" rel="noopener noreferrer" title="Ver anexo" style="padding:6px 8px;font-size:0;">
                                                    <i class="bi bi-eye" style="font-size:14px;"></i>
                                                </a>
                                                <a href="{{ route('conversations.attachments.show', [$conversation, $attachment]) }}?download=1" class="btn-outline-erpro" title="Baixar anexo" style="padding:6px 8px;font-size:0;">
                                                    <i class="bi bi-download" style="font-size:14px;"></i>
                                                </a>
                                            </div>
                                        </div>
                                    @endforeach
                                    @if($conversation->attachments->count() > 5)
                                        <div style="font-size:12px;color:#64748b;">
                                            +{{ $conversation->attachments->count() - 5 }} anexo(s) no atendimento
                                        </div>
                                    @endif
                                </div>
                            @else
                                <span style="color:#cbd5e1;">-</span>
                            @endif
                        </td>
                        <td>{{ $conversation->currentDepartment?->name ?? '-' }}</td>
                        <td>
                            <span class="badge-erpro {{ $conversation->status === 'closed' ? 'badge-gray' : ($conversation->status === 'waiting' ? 'badge-yellow' : 'badge-green') }}">
                                {{ \App\Models\Conversation::statusLabel($conversation->status) }}
                            </span>
                        </td>
                        <td>{{ $conversation->last_message_at?->format('d/m/Y H:i') ?? '-' }}</td>
                        <td>
                            <a href="{{ route('conversations.show', $conversation) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                <i class="bi bi-eye"></i> Abrir
                            </a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div style="margin-top:14px;">
            {{ $conversations->links() }}
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        if (!csrfToken) {
            return;
        }

        function bindBatchRunner(config) {
            const startButton = document.getElementById(config.buttonId);
            const statusBox = document.getElementById(config.statusId);

            if (!startButton || !statusBox) {
                return;
            }

            let pollingTimer = null;
            const idleHtml = startButton.innerHTML;

            function setStatus(message) {
                statusBox.textContent = message;
            }

            function setButtonState(isLoading) {
                startButton.disabled = isLoading;
                startButton.innerHTML = isLoading
                    ? '<i class="bi bi-arrow-repeat"></i> Processando...'
                    : idleHtml;
            }

            function statusUrl(batchKey) {
                return startButton.dataset.statusUrlTemplate.replace('__BATCH__', batchKey);
            }

            async function pollBatch(batchKey) {
                try {
                    const response = await fetch(statusUrl(batchKey), {
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    const data = await response.json();

                    if (!response.ok || data.success === false) {
                        throw new Error(data.message || config.pollErrorMessage);
                    }

                    const counts = data.counts || {};
                    setStatus(`${config.progressPrefix}: ${counts.processed || 0}/${data.queued || 0} processados, ${counts.pending || 0} pendentes.`);

                    if (data.finished) {
                        window.clearInterval(pollingTimer);
                        pollingTimer = null;
                        setButtonState(false);

                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: counts.failed > 0 ? 'warning' : 'success',
                                title: counts.failed > 0 ? config.doneAlertTitleWarning : config.doneAlertTitleSuccess,
                                html: `
                                    <div style="text-align:left;font-size:14px;">
                                        <div><strong>Concluidos:</strong> ${counts.completed || 0}</div>
                                        <div><strong>Falhas:</strong> ${counts.failed || 0}</div>
                                        <div><strong>Ignorados:</strong> ${counts.skipped || 0}</div>
                                    </div>
                                `,
                                confirmButtonText: 'Atualizar pagina',
                                confirmButtonColor: '#2563eb',
                            }).then(() => window.location.reload());
                        } else {
                            window.location.reload();
                        }
                    }
                } catch (error) {
                    window.clearInterval(pollingTimer);
                    pollingTimer = null;
                    setButtonState(false);
                    setStatus(config.pollFailedStatus);

                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: config.pollFailedTitle,
                            text: error.message || 'Tente novamente em instantes.',
                            confirmButtonColor: '#2563eb',
                        });
                    }
                }
            }

            startButton.addEventListener('click', async function () {
                if (pollingTimer) {
                    return;
                }

                setButtonState(true);
                setStatus(config.startingStatus);

                try {
                    const response = await fetch(startButton.dataset.startUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify(config.buildBody()),
                    });

                    const data = await response.json();

                    if (!response.ok || data.success === false) {
                        throw new Error(data.message || config.startErrorMessage);
                    }

                    if ((data.queued || 0) === 0) {
                        setButtonState(false);
                        setStatus(config.emptyStatus);

                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'info',
                                title: 'Nada para processar',
                                text: data.message || config.emptyStatus,
                                confirmButtonColor: '#2563eb',
                            });
                        }

                        return;
                    }

                    setStatus(config.startedStatus(data.queued));
                    await pollBatch(data.batch_key);
                    pollingTimer = window.setInterval(() => pollBatch(data.batch_key), 3000);
                } catch (error) {
                    setButtonState(false);
                    setStatus(config.startFailedStatus);

                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: config.startFailedTitle,
                            text: error.message || 'Tente novamente em instantes.',
                            confirmButtonColor: '#2563eb',
                        });
                    }
                }
            });
        }

        function currentSearchFilters() {
            const form = document.getElementById('context-search-filters-form');

            if (!form) {
                return {};
            }

            const formData = new FormData(form);

            return {
                context: String(formData.get('context') || ''),
                status: String(formData.get('status') || ''),
                department_id: String(formData.get('department_id') || ''),
                date_from: String(formData.get('date_from') || ''),
                date_to: String(formData.get('date_to') || ''),
                direction: String(formData.get('direction') || ''),
                has_inbound_attachment: formData.get('has_inbound_attachment') === '1',
                attachment_type: String(formData.get('attachment_type') || ''),
                ocr_status: String(formData.get('ocr_status') || ''),
                pix_receipt: formData.get('pix_receipt') === '1',
                has_sale_items: formData.get('has_sale_items') === '1',
            };
        }

        bindBatchRunner({
            buttonId: 'start-ocr-queue-btn',
            statusId: 'ocr-queue-status',
            progressPrefix: 'Fila OCR',
            startingStatus: 'Enfileirando anexos para OCR...',
            emptyStatus: 'Nenhum anexo elegivel pendente para OCR.',
            startFailedStatus: 'Falha ao iniciar a fila OCR.',
            pollFailedStatus: 'Falha ao acompanhar a fila OCR.',
            startFailedTitle: 'Falha ao iniciar a fila OCR',
            pollFailedTitle: 'Falha ao acompanhar a fila OCR',
            startErrorMessage: 'Nao foi possivel iniciar a fila OCR.',
            pollErrorMessage: 'Nao foi possivel consultar a fila OCR.',
            doneAlertTitleSuccess: 'Fila OCR finalizada',
            doneAlertTitleWarning: 'Fila OCR finalizada com alertas',
            startedStatus: (queued) => `Fila OCR iniciada com ${queued} anexo(s).`,
            buildBody: () => ({
                limit: Number(document.getElementById('start-ocr-queue-btn').dataset.limit || 200),
            }),
        });

        bindBatchRunner({
            buttonId: 'start-sale-analysis-btn',
            statusId: 'sale-analysis-status',
            progressPrefix: 'Analise de vendas',
            startingStatus: 'Enfileirando atendimentos para analise de vendas por IA...',
            emptyStatus: 'Nenhum atendimento encontrado para analisar neste recorte.',
            startFailedStatus: 'Falha ao iniciar a analise de vendas por IA.',
            pollFailedStatus: 'Falha ao acompanhar a analise de vendas por IA.',
            startFailedTitle: 'Falha ao iniciar a analise de vendas por IA',
            pollFailedTitle: 'Falha ao acompanhar a analise de vendas por IA',
            startErrorMessage: 'Nao foi possivel iniciar a analise de vendas por IA.',
            pollErrorMessage: 'Nao foi possivel consultar a analise de vendas por IA.',
            doneAlertTitleSuccess: 'Analise de vendas finalizada',
            doneAlertTitleWarning: 'Analise de vendas finalizada com alertas',
            startedStatus: (queued) => `Analise de vendas iniciada com ${queued} atendimento(s).`,
            buildBody: () => ({
                force: true,
                filters: currentSearchFilters(),
            }),
        });
    });
</script>
@endpush
