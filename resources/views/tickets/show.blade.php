@extends('layouts.painel')
@section('title', 'Chamado')

@php
    $statusStyles = [
        'waiting' => 'badge-blue',
        'analysis' => 'badge-yellow',
        'open' => 'badge-green',
        'paused' => 'badge-gray',
        'resolved' => 'badge-green',
        'canceled' => 'badge-red',
        'closed' => 'badge-gray',
    ];
@endphp

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $ticket->internalReferenceCode() }} · {{ $ticket->subject ?: 'Chamado interno' }}</h1>
        <p>{{ $ticket->currentDepartment?->name }} · Cliente {{ $ticket->ticketCustomerName() }} · Aberto por {{ $ticket->requesterDisplayName() }}</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="{{ route('tickets.index') }}" class="btn-outline-erpro"><i class="bi bi-arrow-left"></i> Voltar</a>
        <a href="{{ route('conversations.show', $ticket) }}" class="btn-primary-erpro"><i class="bi bi-chat-dots"></i> Abrir conversa</a>
    </div>
</div>

@if(! ($inventoryModuleReady ?? true))
    <div class="alert-erpro alert-warning-erpro" style="margin-bottom:18px;">
        <i class="bi bi-exclamation-triangle-fill"></i>
        O modulo de inventario ainda nao foi criado neste banco. Rode <code>php artisan migrate</code> antes de registrar baixas de estoque neste chamado.
    </div>
@endif

<div style="display:grid;grid-template-columns:2fr 1fr;gap:18px;align-items:start;">
    <div style="display:grid;gap:18px;">
        <div class="erpro-card">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
                <div>
                    <div style="font-size:12px;color:#64748b;">Resumo do chamado</div>
                    <strong style="font-size:22px;">{{ $ticket->subject ?: 'Sem assunto' }}</strong>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <span class="badge-erpro {{ $statusStyles[$ticket->status] ?? 'badge-gray' }}">{{ \App\Models\Conversation::ticketStatusLabel($ticket->status) }}</span>
                    <span class="badge-erpro {{ in_array($ticket->priority, ['high', 'urgent'], true) ? 'badge-red' : 'badge-gray' }}">{{ \App\Models\Conversation::priorityLabel($ticket->priority) }}</span>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:12px;">
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Cliente</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->ticketCustomerName() }}</div>
                    <div style="margin-top:4px;font-size:12px;color:#64748b;">{{ $ticket->ticketCustomerPhone() ?? 'Telefone nao informado' }}</div>
                    @if($ticket->ticketCustomerEmail())
                        <div style="margin-top:4px;font-size:12px;color:#64748b;">{{ $ticket->ticketCustomerEmail() }}</div>
                    @endif
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Ambiente / setor</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->ticketEnvironment() ?? 'Nao informado' }}</div>
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Sala / ponto</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->ticketRoom() ?? 'Nao informado' }}</div>
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Equipamento / etiqueta</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->metadata['internal_ticket_equipment'] ?? 'Nao informado' }}</div>
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Aberto por</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->requesterDisplayName() }}</div>
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Responsavel atual</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->assignedUser?->name ?? 'Fila do departamento' }}</div>
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Local resumido</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->ticketLocationLabel() }}</div>
                </div>
                <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Ultima atualizacao</div>
                    <div style="margin-top:4px;font-weight:600;">{{ $ticket->last_message_at?->format('d/m/Y H:i') ?? '-' }}</div>
                </div>
            </div>

            <div style="margin-top:16px;">
                <div style="font-size:12px;color:#64748b;text-transform:uppercase;margin-bottom:6px;">Descricao tecnica</div>
                <div style="padding:14px;border:1px solid #e5e7eb;border-radius:12px;background:#fff;line-height:1.7;color:#334155;">
                    {{ $ticket->metadata['internal_ticket_details'] ?? $ticket->last_message ?? 'Sem detalhes registrados.' }}
                </div>
            </div>
        </div>

        <div class="erpro-card">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;margin-bottom:14px;">
                <strong>Baixas de estoque no chamado</strong>
                <a href="{{ route('inventory.index') }}" style="font-size:12px;text-decoration:none;">Gerenciar inventario</a>
            </div>
            <div class="table-responsive-erpro">
                <table class="table-erpro">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Qtde</th>
                            <th>Saldo apos baixa</th>
                            <th>Responsavel</th>
                            <th>Observacao</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($ticket->inventoryMovements as $movement)
                            <tr>
                                <td>{{ $movement->item?->name ?? '-' }}</td>
                                <td>{{ $movement->quantity }}</td>
                                <td>{{ $movement->stock_after }}</td>
                                <td>{{ $movement->user?->name ?? '-' }}</td>
                                <td>{{ $movement->notes ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" style="text-align:center;color:#9ca3af;">Nenhuma baixa registrada neste chamado.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="erpro-card">
            <strong style="display:block;margin-bottom:14px;">Historico recente</strong>
            <div style="display:grid;gap:10px;">
                @forelse($ticket->events->sortByDesc('id')->take(12) as $event)
                    <div style="padding:12px 14px;border:1px solid #e5e7eb;border-radius:12px;background:#fff;">
                        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                            <strong style="font-size:13px;">{{ $event->description }}</strong>
                            <span style="font-size:12px;color:#64748b;">{{ $event->created_at?->format('d/m/Y H:i') }}</span>
                        </div>
                        <div style="font-size:12px;color:#64748b;margin-top:4px;">{{ $event->user?->name ?? 'Sistema' }}</div>
                    </div>
                @empty
                    <div style="color:#9ca3af;">Sem historico registrado.</div>
                @endforelse
            </div>
        </div>
    </div>

    <div style="display:grid;gap:18px;">
        <div class="erpro-card">
            <strong style="display:block;margin-bottom:14px;">Atualizar status</strong>
            <form method="POST" action="{{ route('tickets.status', $ticket) }}" style="display:grid;gap:12px;">
                @csrf
                <div>
                    <label class="form-label-erpro">Novo status</label>
                    <select name="status" class="form-control-erpro" required>
                        @foreach($statusOptions as $value => $label)
                            <option value="{{ $value }}" @selected($ticket->status === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label-erpro">Observacao operacional</label>
                    <textarea name="note" rows="4" class="form-control-erpro" placeholder="Ex.: em analise de rede, aguardando acesso a sala, chamado finalizado com troca de periferico."></textarea>
                </div>
                <button type="submit" class="btn-primary-erpro"><i class="bi bi-arrow-repeat"></i> Salvar status</button>
            </form>
        </div>

        <div class="erpro-card">
            <strong style="display:block;margin-bottom:14px;">Registrar baixa de estoque</strong>
            <form method="POST" action="{{ route('tickets.inventory-consumption', $ticket) }}" style="display:grid;gap:12px;">
                @csrf
                <div>
                    <label class="form-label-erpro">Item</label>
                    <select name="inventory_item_id" class="form-control-erpro" required @disabled(! ($inventoryModuleReady ?? true))>
                        <option value="">Selecione</option>
                        @foreach($inventoryItems as $item)
                            <option value="{{ $item->id }}">{{ $item->name }} · saldo {{ $item->current_stock }} {{ $item->unit }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label-erpro">Quantidade usada</label>
                    <input type="number" min="1" name="quantity" class="form-control-erpro" required @disabled(! ($inventoryModuleReady ?? true))>
                </div>
                <div>
                    <label class="form-label-erpro">Observacao</label>
                    <textarea name="notes" rows="3" class="form-control-erpro" placeholder="Ex.: troca de teclado do laboratorio 2." @disabled(! ($inventoryModuleReady ?? true))></textarea>
                </div>
                <button type="submit" class="btn-primary-erpro" @disabled(! ($inventoryModuleReady ?? true))><i class="bi bi-box-arrow-down"></i> Dar baixa</button>
            </form>
        </div>

        <div class="erpro-card">
            <strong style="display:block;margin-bottom:14px;">Mensagens recentes</strong>
            <div style="display:grid;gap:10px;">
                @forelse($ticket->messages->sortByDesc('id')->take(8) as $message)
                    <div style="padding:12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;">
                        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                            <strong style="font-size:12px;">{{ $message->senderUser?->name ?? ucfirst($message->sender_type) }}</strong>
                            <span style="font-size:12px;color:#64748b;">{{ $message->created_at?->format('d/m/Y H:i') }}</span>
                        </div>
                        <div style="font-size:13px;color:#334155;margin-top:6px;">{{ $message->body ?: '[sem texto]' }}</div>
                    </div>
                @empty
                    <div style="color:#9ca3af;">Sem mensagens registradas.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
