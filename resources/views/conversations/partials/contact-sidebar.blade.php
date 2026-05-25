<aside>
    <div class="erpro-card mb-3" id="contactDetailsCard">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px;">
            <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;">
                <i class="bi bi-person-lines-fill"></i> Contato
            </div>
            @if($canEditContact)
                <button type="button" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;" data-bs-toggle="modal" data-bs-target="#contactEditModal">
                    <i class="bi bi-pencil"></i> Editar
                </button>
            @endif
        </div>
        <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;">
            @if($conversation->contact?->photoUrl())
                <button
                    type="button"
                    data-bs-toggle="modal"
                    data-bs-target="#contactPhotoModal"
                    style="padding:0;border:0;background:transparent;line-height:0;border-radius:16px;"
                    aria-label="Ampliar foto do contato"
                    title="Clique para ampliar"
                >
                    <img src="{{ $conversation->contact->photoUrl() }}" alt="Foto do contato" style="width:58px;height:58px;border-radius:16px;object-fit:cover;border:1px solid #dbe3f0;cursor:zoom-in;">
                </button>
            @else
                <div style="width:58px;height:58px;border-radius:16px;background:#eff6ff;color:#1d4ed8;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:800;border:1px solid #dbe3f0;">
                    {{ strtoupper(substr($conversation->contact?->name ?? 'C', 0, 1)) }}
                </div>
            @endif
            <div style="min-width:0;">
                <div style="font-size:16px;font-weight:700;color:#111827;">{{ $conversation->contact?->name ?? 'Contato sem nome' }}</div>
                <div style="font-size:13px;color:#6b7280;">{{ $conversation->contact?->phone ?? '-' }}</div>
            </div>
        </div>
        <div class="detail-row"><span>Nome</span><span>{{ $conversation->contact?->name ?? '-' }}</span></div>
        <div class="detail-row"><span>Telefone</span><span>{{ $conversation->contact?->phone ?? '-' }}</span></div>
        <div class="detail-row"><span>Tipo</span><span>{{ $contactTypeOptions[$conversation->contact?->contact_type ?? 'unknown'] ?? ($conversation->contact?->contact_type ?? '-') }}</span></div>
        <div class="detail-row"><span>E-mail</span><span>{{ $conversation->contact?->email ?? '-' }}</span></div>
        <div class="detail-row"><span>Documento</span><span>{{ $conversation->contact?->document ?? '-' }}</span></div>
        <div class="detail-row"><span>Aluno principal</span><span>{{ $conversation->contact?->student_name ?? '-' }}</span></div>
        <div class="detail-row"><span>Relacionamento</span><span>{{ $conversation->contact?->relationship ?? '-' }}</span></div>
        <div style="margin-top:12px;">
            <div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;margin-bottom:6px;">Alunos vinculados</div>
            @if($conversation->contact && $conversation->contact->students->isNotEmpty())
                <div style="display:flex;flex-wrap:wrap;gap:6px;">
                    @foreach($conversation->contact->students as $student)
                        <span class="badge-erpro badge-blue">{{ $student->name }}</span>
                    @endforeach
                </div>
            @else
                <div style="font-size:12px;color:#9ca3af;">Nenhum aluno vinculado.</div>
            @endif
        </div>
        <div style="margin-top:12px;">
            <div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;margin-bottom:6px;">Turmas vinculadas</div>
            @if($conversation->contact && $conversation->contact->classrooms->isNotEmpty())
                <div style="display:flex;flex-wrap:wrap;gap:6px;">
                    @foreach($conversation->contact->classrooms as $classroom)
                        <span class="badge-erpro badge-gray">{{ $classroom->name }}</span>
                    @endforeach
                </div>
            @else
                <div style="font-size:12px;color:#9ca3af;">Nenhuma turma vinculada.</div>
            @endif
        </div>
        <div style="margin-top:12px;">
            <div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;margin-bottom:6px;">Tags</div>
            @if($conversation->contact && $conversation->contact->tags->isNotEmpty())
                <div style="display:flex;flex-wrap:wrap;gap:6px;">
                    @foreach($conversation->contact->tags as $tag)
                        <span class="badge-erpro badge-yellow">{{ $tag->name }}</span>
                    @endforeach
                </div>
            @else
                <div style="font-size:12px;color:#9ca3af;">Nenhuma tag definida.</div>
            @endif
        </div>
        <div style="font-size:12.5px;color:#6b7280;margin-top:10px;">{{ $conversation->contact?->notes ?: 'Sem observacoes.' }}</div>
    </div>

    <div class="erpro-card mb-3">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;margin-bottom:10px;">
            <i class="bi bi-info-circle"></i> Operacional
        </div>
        <div class="detail-row"><span>Departamento</span><span>{{ $conversation->currentDepartment?->name }}</span></div>
        <div class="detail-row"><span>Horario</span><span>{{ $departmentHoursLabel }}</span></div>
        <div class="detail-row"><span>Status horario</span><span>{{ $isDepartmentOpen ? 'Dentro do horario' : 'Fora do horario' }}</span></div>
        <div class="detail-row"><span>Atendente</span><span>{{ $conversation->assignedUser?->name ?? 'Nao atribuido' }}</span></div>
        <div class="detail-row"><span>Abertura</span><span>{{ $conversation->created_at?->format('d/m/Y H:i') }}</span></div>
        <div class="detail-row"><span>Ultima interacao</span><span>{{ $conversation->last_message_at?->format('d/m/Y H:i') ?? '-' }}</span></div>
        @if($conversation->metadata['previous_closed_department_id'] ?? false)
            <div class="detail-row"><span>Ultimo setor antes do encerramento</span><span>{{ $conversation->events->firstWhere('event_type', 'conversation.reopened')?->fromDepartment?->name ?? '#' . $conversation->metadata['previous_closed_department_id'] }}</span></div>
        @endif
    </div>

    <div class="erpro-card mb-3">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;margin-bottom:10px;">
            <i class="bi bi-lightning"></i> Respostas rapidas
        </div>
        @forelse($conversation->currentDepartment?->quickReplies ?? [] as $reply)
            <div style="border:1px solid #e9ecf0;border-radius:8px;padding:9px;margin-bottom:8px;">
                <div style="font-size:13px;font-weight:700;">{{ $reply->title }}</div>
                <div style="font-size:12px;color:#6b7280;">{{ $reply->body }}</div>
            </div>
        @empty
            <div style="font-size:13px;color:#9ca3af;">Nenhuma resposta rapida cadastrada.</div>
        @endforelse
    </div>

    <div class="erpro-card">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#374151;margin-bottom:10px;">
            <i class="bi bi-clock-history"></i> Timeline
        </div>
        @forelse($eventTimeline->take(12) as $event)
            <div class="timeline-item-erpro">
                <div class="timeline-item-top">
                    <span class="badge-erpro timeline-badge-{{ $event['tone'] }}">{{ $event['title'] }}</span>
                    <span class="timeline-time">{{ $event['created_at']?->format('d/m/Y H:i') }}</span>
                </div>
                <div class="timeline-description">{{ $event['description'] }}</div>
                @if($event['department_context'] !== '')
                    <div class="timeline-meta"><i class="bi bi-diagram-3"></i> {{ $event['department_context'] }}</div>
                @endif
                @if($event['user_context'] !== '')
                    <div class="timeline-meta"><i class="bi bi-person"></i> {{ $event['user_context'] }}</div>
                @endif
            </div>
        @empty
            <div style="font-size:13px;color:#9ca3af;">Nenhum evento registrado.</div>
        @endforelse
    </div>
</aside>

@if($conversation->contact?->photoUrl())
    <div class="modal fade" id="contactPhotoModal" tabindex="-1" aria-labelledby="contactPhotoModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content" style="background:#0f172a;border:0;">
                <div class="modal-header" style="border-bottom:0;padding-bottom:0;">
                    <div>
                        <h5 class="modal-title" id="contactPhotoModalLabel" style="color:#f8fafc;">{{ $conversation->contact?->name ?? 'Contato' }}</h5>
                        <div style="font-size:12px;color:#cbd5e1;">{{ $conversation->contact?->phone ?? '' }}</div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body" style="padding-top:12px;">
                    <img
                        src="{{ $conversation->contact->photoUrl() }}"
                        alt="Foto ampliada do contato"
                        style="width:100%;max-height:75vh;object-fit:contain;border-radius:18px;background:#020617;"
                    >
                </div>
            </div>
        </div>
    </div>
@endif
