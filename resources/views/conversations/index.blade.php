
,@extends('layouts.painel')
@section('title', 'Central WhatsApp')
@section('body-class', 'conversation-index-workspace')

@section('content')
@if(auth()->user()?->hasGlobalManagementAccess() && ! request()->attributes->has('platform_view'))
    <a href="{{ route('conversations.deleted') }}" class="btn-outline-erpro" style="display:inline-flex;margin:8px;">Atendimentos excluídos</a>
@endif
@php
    $workspaceStats = [
        'all' => $conversations->total(),
        'unread' => $stats['unread'],
        'mine' => $stats['mine'],
        'waiting' => $stats['waiting'],
    ];
@endphp
<div class="atende-workspace is-empty">
    <span class="visually-hidden">Central de Atendimento · Meus atendimentos · Interno portal · Sem responsavel</span>
    @include('conversations.partials.workspace-list', ['activeConversationId' => null])

    <section class="atende-chat atende-chat-empty">
        @if(!$whatsappConnected)
            <div style="width:min(520px,calc(100% - 40px));background:#fff;border:1px solid #dce5e8;border-radius:18px;padding:28px;box-shadow:0 14px 40px rgba(15,59,54,.08);text-align:left;">
                <div style="width:52px;height:52px;border-radius:16px;background:#dff6f0;color:#087f6d;display:grid;place-items:center;font-size:24px;margin-bottom:18px;"><i class="bi bi-whatsapp"></i></div>
                <div style="font-size:12px;font-weight:800;letter-spacing:.08em;color:#087f6d;text-transform:uppercase;margin-bottom:7px;">Primeiro passo</div>
                <h2 style="margin:0 0 8px;">Conecte o WhatsApp da empresa</h2>
                <p style="margin:0 0 20px;max-width:440px;">Conecte um canal de WhatsApp liberado para sua empresa. O FeliTalk não solicitará senhas ou tokens da Meta.</p>
                @if($canManageWhatsappOnboarding)
                    @if($metaAllowed || $evolutionAllowed)
                        <div style="display:flex;gap:9px;flex-wrap:wrap;">
                            @if($metaAllowed)
                                <a href="{{ route('settings.whatsapp-instances.index') }}" class="atende-primary-action" style="text-decoration:none;">
                                    <i class="bi bi-facebook"></i> Conectar com a Meta
                                </a>
                            @endif
                            @if($evolutionAllowed)
                                <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal">
                                    <i class="bi bi-qr-code"></i> Conectar por QR
                                </button>
                            @endif
                        </div>
                    @else
                        <div style="font-size:13px;color:#64748b;background:#f3f6f8;border-radius:10px;padding:12px 14px;">Nenhum provider de WhatsApp está liberado nesta licença.</div>
                    @endif
                @else
                    <div style="font-size:13px;color:#64748b;background:#f3f6f8;border-radius:10px;padding:12px 14px;">Solicite ao administrador da empresa que conclua esta conexao.</div>
                @endif
            </div>
        @else
            <div class="atende-empty-chat-mark"><i class="bi bi-chat-heart"></i></div>
            <h2>Central de atendimento</h2>
            <p>Selecione uma conversa para atender, consultar o historico e acessar o contexto do contato.</p>
            @if($canStartConversation)
                <button type="button" class="atende-primary-action" data-bs-toggle="modal" data-bs-target="#startConversationModal">
                    <i class="bi bi-plus-lg"></i> Novo atendimento
                </button>
            @endif
        @endif
    </section>

    <aside class="atende-context atende-context-empty">
        <header><strong>Contexto do atendimento</strong></header>
        <div><i class="bi bi-person-vcard"></i><span>Os dados do contato aparecerao aqui.</span></div>
    </aside>
</div>

@if(!$whatsappConnected && $evolutionAllowed)
    @include('settings.whatsapp-instances.partials.qr-onboarding')
@endif

@if($canStartConversation)
    <div class="modal fade" id="startConversationModal" tabindex="-1" aria-labelledby="startConversationModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="startConversationModalLabel">Nova conversa</h5>
                        <div style="font-size:12px;color:#6b7280;">Inicie um atendimento com um contato cadastrado ou um novo numero de WhatsApp.</div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <form method="POST" action="{{ route('conversations.start') }}">
                    @csrf
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label-erpro">Instancia WhatsApp</label>
                                <select name="whatsapp_instance_id" class="form-control-erpro" required>
                                    <option value="">Selecione</option>
                                    @foreach($activeWhatsappInstances as $instance)
                                        <option value="{{ $instance->id }}" @selected(old('whatsapp_instance_id') == $instance->id)>{{ $instance->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Departamento inicial</label>
                                <select name="department_id" class="form-control-erpro" required>
                                    <option value="">Selecione</option>
                                    @foreach($startConversationDepartments as $department)
                                        <option value="{{ $department->id }}" @selected(old('department_id') == $department->id)>{{ $department->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Contato ja cadastrado</label>
                                <select name="contact_id" id="startConversationContactId" class="form-control-erpro" data-placeholder="Buscar contato por nome ou telefone">
                                    <option value="">Cadastrar rapido por nome e telefone</option>
                                    @foreach($startConversationContacts as $contact)
                                        @php
                                            $linkedStudentNames = $contact->students
                                                ->pluck('name')
                                                ->push($contact->student_name)
                                                ->filter()
                                                ->unique()
                                                ->implode(', ');
                                        @endphp
                                        <option value="{{ $contact->id }}" @selected(old('contact_id') == $contact->id)>{{ $contact->name }} - {{ $contact->phone }}@if($linkedStudentNames && app(\App\Services\Features\FeatureManager::class)->enabled(auth()->user()->organization, 'school')) - Aluno(s): {{ $linkedStudentNames }}@endif</option>
                                    @endforeach
                                </select>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Se selecionar um contato cadastrado, os campos abaixo ficam opcionais.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Nome do contato</label>
                                <input type="text" name="contact_name" id="startConversationContactName" class="form-control-erpro" value="{{ old('contact_name') }}" placeholder="Ex.: Maria Silva">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">WhatsApp do contato</label>
                                <input type="text" name="contact_phone" id="startConversationContactPhone" class="form-control-erpro" value="{{ old('contact_phone') }}" placeholder="Ex.: 11999999999, 5511999999999 ou +5511999999999">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Se informar sem DDI, o sistema completa com 55 ao iniciar a conversa.</div>
                            </div>
                            @if($canSelectCompanyContext)<div class="col-12" id="startConversationCompanyField" hidden>
                                <label class="form-label-erpro">Empresa representada neste atendimento</label>
                                <select name="customer_company_id" id="startConversationCompanyId" class="form-control-erpro">
                                    <option value="">Sem contexto empresarial definido</option>
                                </select>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Quando houver mais de uma empresa, escolha somente se o contexto estiver claro.</div>
                            </div>@endif
                            <div class="col-12">
                                <label class="form-label-erpro">Primeira mensagem</label>
                                <textarea name="body" class="form-control-erpro" rows="4" placeholder="Digite a primeira mensagem para o cliente..." required>{{ old('body') }}</textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn-primary-erpro">
                            <i class="bi bi-send"></i> Iniciar conversa
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif
@endsection

@push('scripts')
@include('conversations.partials.sync-script')
<script>

    const startConversationContactId = document.getElementById('startConversationContactId');
    const startConversationContactName = document.getElementById('startConversationContactName');
    const startConversationContactPhone = document.getElementById('startConversationContactPhone');
    const startConversationCompanyField = document.getElementById('startConversationCompanyField');
    const startConversationCompanyId = document.getElementById('startConversationCompanyId');
    const contactCompanies = @json($canSelectCompanyContext ? $startConversationContacts->mapWithKeys(fn ($contact) => [$contact->id => $contact->customerCompanies->map(fn ($company) => ['id' => $company->id, 'name' => $company->displayName(), 'tax_id' => $company->tax_id])->values()]) : []);

    function toggleStartConversationManualFields() {
        const hasExistingContact = !! startConversationContactId?.value;

        if (startConversationContactName) {
            startConversationContactName.disabled = hasExistingContact;
        }

        if (startConversationContactPhone) {
            startConversationContactPhone.disabled = hasExistingContact;
        }

        const companies = hasExistingContact ? (contactCompanies[startConversationContactId.value] || []) : [];
        if (startConversationCompanyId) {
            const selected = startConversationCompanyId.value || @json((string) old('customer_company_id'));
            startConversationCompanyId.innerHTML = '<option value="">Sem contexto empresarial definido</option>';
            companies.forEach(company => {
                const option = document.createElement('option');
                option.value = String(company.id);
                option.textContent = company.name + (company.tax_id ? ` · ${company.tax_id}` : '');
                option.selected = option.value === selected;
                startConversationCompanyId.appendChild(option);
            });
        }
        if (startConversationCompanyField) startConversationCompanyField.hidden = companies.length === 0;
    }

    startConversationContactId?.addEventListener('change', toggleStartConversationManualFields);
    toggleStartConversationManualFields();

    @if($errors->any() && old('body'))
        const startConversationModalElement = document.getElementById('startConversationModal');
        if (startConversationModalElement && window.bootstrap) {
            window.addEventListener('load', function () {
                bootstrap.Modal.getOrCreateInstance(startConversationModalElement).show();
            });
        }
    @endif
</script>
@endpush
