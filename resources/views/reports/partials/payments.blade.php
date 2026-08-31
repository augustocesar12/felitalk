<div class="reports-section-heading mt-4">
    <div>
        <h2>Financeiro por departamento</h2>
        <p>Cobrancas geradas no recorte, com visao de receita, pendencias e desempenho por produto.</p>
    </div>
</div>

<div id="reportsKpiGrid" class="reports-kpi-grid">
    <div class="reports-kpi reports-kpi-primary">
        <div class="reports-kpi-label">Cobrancas no recorte</div>
        <div class="reports-kpi-value">{{ $paymentSummary['total'] }}</div>
        <div class="reports-kpi-note">Todas as cobrancas filtradas.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Valor bruto</div>
        <div class="reports-kpi-value">{{ $formatMoney($paymentSummary['gross_amount']) }}</div>
        <div class="reports-kpi-note">Soma de todas as cobrancas.</div>
    </div>
    <div class="reports-kpi reports-kpi-primary">
        <div class="reports-kpi-label">Valor pago</div>
        <div class="reports-kpi-value">{{ $formatMoney($paymentSummary['paid_amount']) }}</div>
        <div class="reports-kpi-note">{{ $paymentSummary['paid_total'] }} cobranca(s) liquidadas.</div>
    </div>
    <div class="reports-kpi reports-kpi-warning">
        <div class="reports-kpi-label">Valor pendente</div>
        <div class="reports-kpi-value">{{ $formatMoney($paymentSummary['pending_amount']) }}</div>
        <div class="reports-kpi-note">{{ $paymentSummary['pending_total'] }} aguardando pagamento.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Ticket medio</div>
        <div class="reports-kpi-value">{{ $paymentSummary['avg_ticket_amount'] !== null ? $formatMoney($paymentSummary['avg_ticket_amount']) : '-' }}</div>
        <div class="reports-kpi-note">Media geral por cobranca.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Ticket medio pago</div>
        <div class="reports-kpi-value">{{ $paymentSummary['avg_paid_ticket_amount'] !== null ? $formatMoney($paymentSummary['avg_paid_ticket_amount']) : '-' }}</div>
        <div class="reports-kpi-note">Media apenas das liquidadas.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Conversao financeira</div>
        <div class="reports-kpi-value">{{ $paymentSummary['conversion_percent'] !== null ? number_format($paymentSummary['conversion_percent'], 1, ',', '.') . '%' : '-' }}</div>
        <div class="reports-kpi-note">Percentual pago sobre o total emitido.</div>
    </div>
    <div class="reports-kpi reports-kpi-danger">
        <div class="reports-kpi-label">Falhas / expiradas</div>
        <div class="reports-kpi-value">{{ $paymentSummary['failed_total'] + $paymentSummary['expired_total'] }}</div>
        <div class="reports-kpi-note">{{ $paymentSummary['failed_total'] }} falhas e {{ $paymentSummary['expired_total'] }} expiradas.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Canceladas</div>
        <div class="reports-kpi-value">{{ $paymentSummary['canceled_total'] }}</div>
        <div class="reports-kpi-note">Cancelamentos manuais ou operacionais.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Reembolsadas</div>
        <div class="reports-kpi-value">{{ $paymentSummary['refunded_total'] }}</div>
        <div class="reports-kpi-note">Pagamentos devolvidos.</div>
    </div>
</div>

<div class="reports-split-grid">
    <div class="erpro-card reports-table-card table-responsive-erpro">
        <div class="reports-section-heading">
            <div>
                <h2>Financeiro por departamento</h2>
                <p>Comparativo de emissao, pagamento e pendencias.</p>
            </div>
        </div>

        <table class="table-erpro">
            <thead>
                <tr>
                    <th>Departamento</th>
                    <th>Total</th>
                    <th>Pagas</th>
                    <th>Pendentes</th>
                    <th>Bruto</th>
                    <th>Pago</th>
                </tr>
            </thead>
            <tbody>
                @forelse($paymentByDepartment as $row)
                    <tr>
                        <td>{{ $row['department'] }}</td>
                        <td>{{ $row['total'] }}</td>
                        <td>{{ $row['paid_total'] }}</td>
                        <td>{{ $row['pending_total'] }}</td>
                        <td>{{ $formatMoney($row['gross_amount']) }}</td>
                        <td>{{ $formatMoney($row['paid_amount']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">Nenhuma cobranca encontrada com os filtros selecionados.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="erpro-card reports-table-card table-responsive-erpro">
        <div class="reports-section-heading">
            <div>
                <h2>Financeiro por provider</h2>
                <p>Volume e resultado por integracao.</p>
            </div>
        </div>

        <table class="table-erpro">
            <thead>
                <tr>
                    <th>Provider</th>
                    <th>Total</th>
                    <th>Pagas</th>
                    <th>Bruto</th>
                    <th>Pago</th>
                </tr>
            </thead>
            <tbody>
                @forelse($paymentByProvider as $row)
                    <tr>
                        <td>{{ $row['provider'] }}</td>
                        <td>{{ $row['total'] }}</td>
                        <td>{{ $row['paid_total'] }}</td>
                        <td>{{ $formatMoney($row['gross_amount']) }}</td>
                        <td>{{ $formatMoney($row['paid_amount']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">Nenhuma cobranca encontrada com os filtros selecionados.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Produtos mais cobrados</h2>
            <p>Volume por item configurado no departamento.</p>
        </div>
    </div>

    <table class="table-erpro">
        <thead>
            <tr>
                <th>Produto</th>
                <th>Cobrancas</th>
                <th>Quantidade</th>
                <th>Bruto</th>
                <th>Pago</th>
            </tr>
        </thead>
        <tbody>
            @forelse($paymentByProduct as $row)
                <tr>
                    <td>{{ $row['product'] }}</td>
                    <td>{{ $row['total'] }}</td>
                    <td>{{ $row['quantity'] }}</td>
                    <td>{{ $formatMoney($row['gross_amount']) }}</td>
                    <td>{{ $formatMoney($row['paid_amount']) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5">Nenhuma cobranca encontrada com os filtros selecionados.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Listagem financeira detalhada</h2>
            <p>Use os filtros acima e exporte exatamente este recorte em XLS.</p>
        </div>
        <a href="{{ route('reports.export-payments-xls', request()->query()) }}" class="btn-outline-erpro">
            <i class="bi bi-file-earmark-excel"></i> Exportar listagem
        </a>
    </div>

    <table class="table-erpro reports-detail-table js-erpro-datatable" data-datatable-mode="full" data-page-length="20">
        <thead>
            <tr>
                <th>Cobranca</th>
                <th>Cliente / pagador</th>
                <th>Departamento</th>
                <th>Produto</th>
                <th>Status</th>
                <th>Provider</th>
                <th>Valor</th>
                <th>Datas</th>
                <th>Homologação PagBank</th>
                <th>Operacao</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $payment)
                @php
                    $payer = $payment->payer_snapshot ?? [];
                    $conversation = $payment->conversation;
                    $pagBankHomologation = $payment->provider === 'pagbank'
                        ? ($payment->provider_payload['local_homologation'] ?? [])
                        : [];
                @endphp
                <tr>
                    <td>
                        <strong>{{ $payment->provider_payment_id ?: ('Cobranca #' . $payment->id) }}</strong>
                        <div class="reports-cell-sub">
                            Ref. {{ $payment->external_reference ?: '-' }}
                        </div>
                    </td>
                    <td>
                        <strong>{{ $payer['name'] ?? $conversation?->contact?->name ?? 'Nao informado' }}</strong>
                        <div class="reports-cell-sub">
                            {{ $payer['email'] ?? $conversation?->contact?->email ?? '-' }}
                            @if(!empty($payer['tax_id']))
                                - CPF {{ $payer['tax_id'] }}
                            @endif
                        </div>
                    </td>
                    <td>
                        {{ $payment->department?->name ?? '-' }}
                        <div class="reports-cell-sub">
                            {{ $conversation?->assignedUser?->name ?? ($payment->createdBy?->name ?? 'Sem operador') }}
                        </div>
                    </td>
                    <td>
                        <strong>{{ $payment->product_name ?: ($payment->product?->name ?? 'Produto nao informado') }}</strong>
                        <div class="reports-cell-sub">
                            {{ $payment->quantity }} x {{ $payment->formattedUnitAmount() }}
                        </div>
                    </td>
                    <td>{{ \App\Models\ConversationPayment::statusLabel($payment->status) }}</td>
                    <td>{{ \Illuminate\Support\Str::headline($payment->provider) }}</td>
                    <td>
                        <strong>{{ $payment->formattedAmount() }}</strong>
                    </td>
                    <td>
                        <div class="reports-cell-sub">Criada: {{ $payment->created_at?->format('d/m/Y H:i') ?? '-' }}</div>
                        <div class="reports-cell-sub">Pago: {{ $payment->paid_at?->format('d/m/Y H:i') ?? '-' }}</div>
                        <div class="reports-cell-sub">Expira: {{ $payment->expires_at?->format('d/m/Y H:i') ?? '-' }}</div>
                    </td>
                    <td>
                        @if($payment->provider !== 'pagbank')
                            <span class="reports-cell-sub">Não se aplica</span>
                        @elseif(!empty($pagBankHomologation['request_path']) && !empty($pagBankHomologation['response_path']))
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <a href="{{ route('reports.payments.pagbank-homologation', [$payment, 'request']) }}" class="btn-outline-erpro reports-open-button">
                                    <i class="bi bi-download"></i> Criação request
                                </a>
                                <a href="{{ route('reports.payments.pagbank-homologation', [$payment, 'response']) }}" class="btn-outline-erpro reports-open-button">
                                    <i class="bi bi-download"></i> Criação response
                                </a>
                            </div>
                            <div class="reports-cell-sub" style="margin-top:5px;">Capturado em {{ !empty($pagBankHomologation['captured_at']) ? \Illuminate\Support\Carbon::parse($pagBankHomologation['captured_at'])->format('d/m/Y H:i') : '-' }}</div>
                        @else
                            <strong style="font-size:12px;color:#b45309;">Não capturado</strong>
                            <div class="reports-cell-sub">Disponível somente para cobranças geradas após a atualização.</div>
                        @endif
                        @if(!empty($pagBankHomologation['paid_webhook_request_path']) && !empty($pagBankHomologation['paid_webhook_response_path']))
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;">
                                <a href="{{ route('reports.payments.pagbank-homologation', [$payment, 'paid-webhook-request']) }}" class="btn-outline-erpro reports-open-button">
                                    <i class="bi bi-download"></i> Webhook PAID request
                                </a>
                                <a href="{{ route('reports.payments.pagbank-homologation', [$payment, 'paid-webhook-response']) }}" class="btn-outline-erpro reports-open-button">
                                    <i class="bi bi-download"></i> Webhook PAID response
                                </a>
                            </div>
                        @elseif($payment->provider === 'pagbank')
                            <div class="reports-cell-sub" style="margin-top:7px;">Webhook PAID ainda não capturado.</div>
                        @endif
                    </td>
                    <td>
                        @if($conversation)
                            <a href="{{ route('conversations.show', $conversation) }}" class="btn-outline-erpro reports-open-button">
                                <i class="bi bi-eye"></i> Abrir
                            </a>
                        @else
                            <span class="reports-cell-sub">Sem conversa vinculada</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="10">Nenhuma cobranca encontrada com os filtros selecionados.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
