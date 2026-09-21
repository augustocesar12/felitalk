@extends('layouts.painel')
@section('title', 'Solicitacoes LGPD')

@section('content')
<div class="page-header">
    <div>
        <h1>Solicitacoes LGPD</h1>
        <p>Registre, acompanhe e conclua pedidos de titulares com rastreabilidade operacional.</p>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="erpro-card">
            <h2 style="font-size:18px;margin-bottom:12px;">Nova solicitacao</h2>
            <form method="POST" action="{{ route('settings.privacy-requests.store') }}">
                @csrf
                <div class="mb-3">
                    <label class="form-label-erpro">Titular</label>
                    <input type="text" name="requester_name" class="form-control-erpro" value="{{ old('requester_name') }}" required>
                </div>
                <div class="mb-3">
                    <label class="form-label-erpro">E-mail</label>
                    <input type="email" name="requester_email" class="form-control-erpro" value="{{ old('requester_email') }}">
                </div>
                <div class="mb-3">
                    <label class="form-label-erpro">Telefone</label>
                    <input type="text" name="requester_phone" class="form-control-erpro" value="{{ old('requester_phone') }}">
                </div>
                <div class="mb-3">
                    <label class="form-label-erpro">Contato vinculado</label>
                    <select name="contact_id" class="form-control-erpro">
                        <option value="">Nao vincular agora</option>
                        @foreach($contacts as $contact)
                            <option value="{{ $contact->id }}" @selected((string) old('contact_id') === (string) $contact->id)>
                                {{ $contact->name }} - {{ $contact->phone }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label-erpro">Tipo de solicitacao</label>
                    <select name="request_type" class="form-control-erpro" required>
                        @foreach($typeOptions as $value => $label)
                            <option value="{{ $value }}" @selected(old('request_type') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label-erpro">Descricao</label>
                    <textarea name="notes" class="form-control-erpro" rows="5" required>{{ old('notes') }}</textarea>
                </div>
                <button type="submit" class="btn-primary-erpro">
                    <i class="bi bi-plus-lg"></i> Registrar solicitacao
                </button>
            </form>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="erpro-card table-responsive-erpro">
            @if($requests->isEmpty())
                <div style="padding:24px 12px;text-align:center;color:#9ca3af;">
                    Nenhuma solicitacao LGPD registrada.
                </div>
            @else
                <table class="table-erpro js-erpro-datatable ft-mobile-stacked-table" data-datatable-mode="full" data-page-length="10">
                    <thead>
                        <tr>
                            <th>Solicitacao</th>
                            <th>Contato</th>
                            <th>Status</th>
                            <th>Descricao</th>
                            <th class="no-sort" style="width:260px;">Tratativa</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($requests as $privacyRequest)
                            <tr>
                                <td data-label="Solicitação">
                                    <strong>#{{ $privacyRequest->id }} - {{ $privacyRequest->requester_name }}</strong>
                                    <div style="font-size:12px;color:#6b7280;">{{ $typeOptions[$privacyRequest->request_type] ?? $privacyRequest->request_type }}</div>
                                    @if($privacyRequest->requester_email)
                                        <div style="font-size:12px;color:#6b7280;">{{ $privacyRequest->requester_email }}</div>
                                    @endif
                                </td>
                                <td data-label="Contato">{{ $privacyRequest->contact?->name ?? '-' }}</td>
                                <td data-label="Status">
                                    <span class="badge-erpro {{ $privacyRequest->status === 'resolved' ? 'badge-green' : ($privacyRequest->status === 'rejected' ? 'badge-red' : 'badge-yellow') }}">
                                        {{ $statusOptions[$privacyRequest->status] ?? $privacyRequest->status }}
                                    </span>
                                    @if($privacyRequest->resolved_at)
                                        <div style="font-size:12px;color:#6b7280;margin-top:6px;">{{ $privacyRequest->resolved_at->format('d/m/Y H:i') }}</div>
                                    @endif
                                </td>
                                <td data-label="Descrição" style="max-width:320px;">
                                    <div style="white-space:pre-wrap;">{{ $privacyRequest->notes }}</div>
                                    @if($privacyRequest->resolution_notes)
                                        <div style="margin-top:8px;font-size:12px;color:#475569;">
                                            <strong>Tratativa:</strong> {{ $privacyRequest->resolution_notes }}
                                        </div>
                                    @endif
                                </td>
                                <td data-label="Tratativa">
                                    <form method="POST" action="{{ route('settings.privacy-requests.update', $privacyRequest) }}">
                                        @csrf
                                        @method('PATCH')
                                        <div style="display:flex;flex-direction:column;gap:8px;">
                                            <select name="status" class="form-control-erpro">
                                                @foreach($statusOptions as $value => $label)
                                                    <option value="{{ $value }}" @selected($privacyRequest->status === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <textarea name="resolution_notes" class="form-control-erpro" rows="3" placeholder="Descreva a decisao ou a acao tomada.">{{ $privacyRequest->resolution_notes }}</textarea>
                                            @if($privacyRequest->contact)
                                                <label style="display:flex;gap:8px;align-items:flex-start;font-size:12px;color:#475569;">
                                                    <input type="checkbox" name="apply_contact_anonymization" value="1">
                                                    <span>Anonimizar o contato vinculado ao concluir.</span>
                                                </label>
                                            @endif
                                            <button type="submit" class="btn-outline-erpro" style="justify-content:center;">
                                                <i class="bi bi-check2-square"></i> Atualizar
                                            </button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</div>
@endsection
