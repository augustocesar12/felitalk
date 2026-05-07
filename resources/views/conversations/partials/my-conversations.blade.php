<div class="erpro-card mb-3">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px;">
        <div>
            <div style="font-size:15px;font-weight:700;color:#111827;">Meus atendimentos</div>
            <div style="font-size:12.5px;color:#6b7280;">
                {{ $currentAttendant ? 'Atendente: ' . $currentAttendant->name : 'Nenhum atendente selecionado' }}
            </div>
        </div>
        <a href="{{ route('conversations.index', ['filter' => 'mine']) }}" class="{{ $filter === 'mine' ? 'btn-primary-erpro' : 'btn-outline-erpro' }}">
            <i class="bi bi-person-check"></i> Ver meus atendimentos
        </a>
    </div>
    @if($myConversations->isEmpty())
        <div style="font-size:13px;color:#9ca3af;padding:10px 0;">Nenhum atendimento atribuido a voce no momento.</div>
    @else
        <div class="row g-2">
            @foreach($myConversations as $item)
                <div class="col-md-6 col-xl-4">
                    <a href="{{ route('conversations.show', $item) }}" style="display:block;text-decoration:none;color:inherit;border:1px solid #e9ecf0;border-radius:10px;padding:12px;background:#fff;">
                        <div style="display:flex;justify-content:space-between;gap:8px;">
                            <strong style="font-size:13.5px;">{{ $item->contact?->name ?: $item->contact?->phone }}</strong>
                            @if($item->unread_count)
                                <span class="badge-erpro badge-red">{{ $item->unread_count }}</span>
                            @endif
                        </div>
                        <div style="font-size:12px;color:#6b7280;margin-top:4px;">{{ $item->currentDepartment?->name }} · {{ $item->status }}</div>
                        <div style="font-size:12px;color:#9ca3af;margin-top:6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $item->last_message ?: '-' }}</div>
                    </a>
                </div>
            @endforeach
        </div>
    @endif
</div>
