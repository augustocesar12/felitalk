@php($outsideHoursConversationIds = $outsideHoursConversationIds ?? [])
<div class="erpro-card table-responsive-erpro">
    @if($conversations->isEmpty())
        <div style="text-align:center;padding:48px 0;color:#9ca3af;">
            <i class="bi bi-chat-dots" style="font-size:34px;display:block;margin-bottom:12px;opacity:.5;"></i>
            <p style="font-size:14px;">Nenhum atendimento encontrado.</p>
        </div>
    @else
        <table class="table erpro-table js-erpro-datatable" data-datatable-mode="full" data-mobile-mode="compact" data-page-length="10">
            <thead>
                <tr>
                    <th>Contato</th>
                    <th>Departamento</th>
                    <th>Atendente</th>
                    <th>Ultima mensagem</th>
                    <th>Status</th>
                    <th>Prioridade</th>
                    <th>Nao lidas</th>
                    <th class="no-sort" style="width:90px;">Acoes</th>
                </tr>
            </thead>
            <tbody>
                @foreach($conversations as $conversation)
                    <tr @if($conversation->unread_count) style="background:#eff6ff;" @endif>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px;">
                                @if($conversation->unread_count)
                                    <span title="Atendimento com mensagens nao lidas" style="width:9px;height:9px;border-radius:999px;background:#2563eb;box-shadow:0 0 0 4px #dbeafe;display:inline-block;flex:0 0 auto;"></span>
                                @else
                                    <span style="width:9px;height:9px;display:inline-block;flex:0 0 auto;"></span>
                                @endif
                                <div>
                                    <div style="font-weight:700;color:#111827;">
                                        {{ $conversation->origin === 'internal_portal' ? ($conversation->internalReferenceCode() . ' Â· ' . ($conversation->subject ?: 'Solicitacao interna')) : ($conversation->contact?->name ?: $conversation->contact?->phone) }}
                                    </div>
                                    <div style="font-size:12px;color:#6b7280;">
                                        @if($conversation->origin === 'internal_portal')
                                            Solicitante: {{ $conversation->requesterUser?->name ?? ($conversation->metadata['requester_name'] ?? 'Nao identificado') }} · Canal interno
                                        @else
                                            {{ $conversation->contact?->phone }}
                                            @if($conversation->contact?->contact_type)
                                                · {{ \App\Models\Contact::typeLabel($conversation->contact->contact_type) }}
                                            @endif
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="badge-erpro badge-blue">{{ $conversation->currentDepartment?->name ?? '-' }}</span>
                            @if($conversation->origin === 'internal_portal')
                                <div style="font-size:11px;color:#6b7280;margin-top:4px;">Interno portal</div>
                            @endif
                            @if(in_array($conversation->id, $outsideHoursConversationIds, true))
                                <div style="font-size:11px;color:#c2410c;margin-top:4px;">Fora do horario</div>
                            @endif
                        </td>
                        <td>
                            {{ $conversation->assignedUser?->name ?? 'Fila do departamento' }}
                            @if(! $conversation->assignedUser && $conversation->status !== 'closed')
                                <div style="font-size:11px;color:#dc2626;margin-top:4px;">Sem responsavel</div>
                            @endif
                        </td>
                        <td>
                            <div style="max-width:320px;">{{ $conversation->last_message ?: '-' }}</div>
                            <div style="font-size:11.5px;color:#9ca3af;">{{ $conversation->last_message_at?->format('d/m/Y H:i') ?? '-' }}</div>
                        </td>
                        <td>
                            <span class="badge-erpro {{ $conversation->status === 'closed' ? 'badge-gray' : ($conversation->status === 'waiting' ? 'badge-yellow' : 'badge-green') }}">{{ \App\Models\Conversation::statusLabel($conversation->status) }}</span>
                            @if($conversation->isInternalPortal())
                                <div style="margin-top:6px;">
                                    <span class="badge-erpro {{ $conversation->internalRequestType() === 'ticket' ? 'badge-yellow' : 'badge-blue' }}">
                                        {{ $conversation->internalRequestType() === 'ticket' ? 'Ticket' : 'Solicitacao interna' }}
                                    </span>
                                </div>
                            @endif
                        </td>
                        <td><span class="badge-erpro {{ in_array($conversation->priority, ['high', 'urgent'], true) ? 'badge-red' : 'badge-gray' }}">{{ \App\Models\Conversation::priorityLabel($conversation->priority) }}</span></td>
                        <td>
                            @if($conversation->unread_count)
                                <span class="badge-erpro badge-red">{{ $conversation->unread_count }}</span>
                            @else
                                <span style="color:#d1d5db;">0</span>
                            @endif
                        </td>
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
