@extends('layouts.painel')
@section('title', 'Contatos')

@section('content')
<div class="page-header">
    <div>
        <h1>Contatos</h1>
        <p>Gerencie pessoas, dados de contato e seus vínculos com empresas.</p>
    </div>
    <a href="{{ route('settings.contacts.create') }}" class="btn-primary-erpro">
        <i class="bi bi-person-plus"></i> Novo contato
    </a>
</div>

<div class="erpro-card table-responsive-erpro ft-desktop-records">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
        <thead>
            <tr>
                <th style="min-width:220px;">Contato</th>
                <th style="min-width:140px;">Tipo</th>
                <th style="min-width:110px;">Status</th>
                <th style="min-width:220px;">Empresas</th>
                @if($schoolEnabled)
                    <th style="min-width:220px;">Alunos</th>
                    <th style="min-width:200px;">Turmas</th>
                @endif
                <th style="min-width:200px;">Tags</th>
                <th class="no-sort" style="width:240px;">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($contacts as $contact)
                <tr>
                    <td>
                        <strong>{{ $contact->name ?: '-' }}</strong>
                        <div style="font-size:12px;color:#6b7280;">{{ $contact->phone }}</div>
                        @if($contact->email)
                            <div style="font-size:12px;color:#6b7280;">{{ $contact->email }}</div>
                        @endif
                    </td>
                    <td>{{ $contactTypeOptions[$contact->contact_type] ?? 'Contato legado' }}</td>
                    <td>
                        @if($contact->is_active)
                            <span class="badge-erpro badge-green">Ativo</span>
                        @else
                            <span class="badge-erpro badge-gray">Inativo</span>
                        @endif
                    </td>
                    <td>
                        @forelse($contact->customerCompanies as $company)
                            <a href="{{ route('customer-companies.show', $company) }}" class="badge-erpro badge-blue" style="margin:0 6px 6px 0;text-decoration:none;">{{ $company->displayName() }}</a>
                        @empty
                            <span style="color:#9ca3af;">Sem empresa</span>
                        @endforelse
                    </td>
                    @if($schoolEnabled)
                    <td>
                        @forelse($contact->students as $student)
                            <span class="badge-erpro badge-blue" style="margin:0 6px 6px 0;">{{ $student->name }}</span>
                        @empty
                            <span style="color:#9ca3af;">Sem alunos</span>
                        @endforelse
                    </td>
                    <td>
                        @forelse($contact->classrooms as $classroom)
                            <span class="badge-erpro badge-gray" style="margin:0 6px 6px 0;">{{ $classroom->name }}</span>
                        @empty
                            <span style="color:#9ca3af;">Sem turmas</span>
                        @endforelse
                    </td>
                    @endif
                    <td>
                        @forelse($contact->tags as $tag)
                            <span class="badge-erpro badge-yellow" style="margin:0 6px 6px 0;">{{ $tag->name }}</span>
                        @empty
                            <span style="color:#9ca3af;">Sem tags</span>
                        @endforelse
                    </td>
                    <td>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;">
                            <a href="{{ route('settings.contacts.edit', $contact) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                <i class="bi bi-pencil"></i> Editar
                            </a>
                            <form method="POST"
                                  action="{{ route('settings.contacts.toggle-active', $contact) }}"
                                  data-swal-confirm="true"
                                  data-swal-icon="question"
                                  data-swal-title="{{ $contact->is_active ? 'Inativar contato?' : 'Reativar contato?' }}"
                                  data-swal-text="{{ $contact->is_active ? 'O contato deixara de aparecer como ativo na operacao.' : 'O contato voltara a ficar disponivel na operacao.' }}"
                                  data-swal-confirm-button="{{ $contact->is_active ? 'Sim, inativar' : 'Sim, reativar' }}">
                                @csrf
                                @method('PATCH')
                                <button type="submit" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                    <i class="bi {{ $contact->is_active ? 'bi-pause-circle' : 'bi-play-circle' }}"></i>
                                    {{ $contact->is_active ? 'Inativar' : 'Reativar' }}
                                </button>
                            </form>
                            <form method="POST"
                                  action="{{ route('settings.contacts.destroy', $contact) }}"
                                  data-swal-confirm="true"
                                  data-swal-icon="warning"
                                  data-swal-title="Excluir contato?"
                                  data-swal-text="Essa acao remove o cadastro permanentemente quando nao houver historico vinculado."
                                  data-swal-confirm-button="Sim, excluir"
                                  data-swal-confirm-color="#dc2626">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;color:#b91c1c;border-color:#fecaca;">
                                    <i class="bi bi-trash"></i> Excluir
                                </button>
                            </form>
                            <form method="POST"
                                  action="{{ route('settings.contacts.anonymize', $contact) }}"
                                  data-swal-confirm="true"
                                  data-swal-icon="warning"
                                  data-swal-title="Anonimizar contato?"
                                  data-swal-text="Os identificadores diretos serao removidos, o historico sera preservado e o cadastro ficara inativo."
                                  data-swal-confirm-button="Sim, anonimizar"
                                  data-swal-confirm-color="#b45309">
                                @csrf
                                @method('PATCH')
                                <button type="submit" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;color:#92400e;border-color:#fcd34d;">
                                    <i class="bi bi-incognito"></i> Anonimizar
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $schoolEnabled ? 8 : 6 }}" style="text-align:center;color:#9ca3af;">Nenhum contato cadastrado.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="ft-mobile-records" aria-label="Contatos">
    @forelse($contacts as $contact)
        <x-mobile-record-card :title="$contact->name ?: 'Contato'" :subtitle="$contact->phone" :status="$contact->is_active ? 'Ativo' : 'Inativo'">
            <p><strong>Tipo:</strong> {{ $contactTypeOptions[$contact->contact_type] ?? 'Contato legado' }}</p>
            @if($contact->email)<p><strong>E-mail:</strong> {{ $contact->email }}</p>@endif
            <p><strong>Empresas:</strong> {{ $contact->customerCompanies->map->displayName()->join(', ') ?: 'Nenhuma' }}</p>
            @if($schoolEnabled)
                <p><strong>Alunos:</strong> {{ $contact->students->pluck('name')->join(', ') ?: 'Nenhum' }}</p>
                <p><strong>Turmas:</strong> {{ $contact->classrooms->pluck('name')->join(', ') ?: 'Nenhuma' }}</p>
            @endif
            <p><strong>Tags:</strong> {{ $contact->tags->pluck('name')->join(', ') ?: 'Nenhuma' }}</p>
            <a class="btn-outline-erpro" href="{{ route('settings.contacts.edit', $contact) }}">Editar contato</a>
        </x-mobile-record-card>
    @empty
        <div class="ft-empty-state"><strong>Nenhum contato cadastrado</strong><p>Cadastre um contato para iniciar atendimentos.</p></div>
    @endforelse
</div>
@endsection
