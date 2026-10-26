@extends('layouts.painel')
@section('title', 'Canais do WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>Canais do WhatsApp</h1>
        <p>Conecte e acompanhe os números usados no atendimento da sua empresa.</p>
    </div>
</div>

<div class="erpro-card" style="margin-bottom:18px;border-color:#bfdbfe;background:linear-gradient(135deg,#eff6ff,#fff);">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:18px;flex-wrap:wrap;">
        <div style="max-width:720px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;"><strong style="color:#0f172a;font-size:17px;"><i class="bi bi-whatsapp"></i> Conectar um número</strong>@if($metaAllowed)<span class="badge-erpro badge-green">Conexão oficial</span>@endif</div>
            @if($metaAllowed)
                <p style="margin:7px 0 0;color:#475569;line-height:1.55;">Você entrará no ambiente seguro da Meta para escolher sua empresa e seu telefone. O FeliTalk não solicitará senhas ou chaves.</p>
            @elseif($evolutionAllowed)
                <p style="margin:7px 0 0;color:#475569;line-height:1.55;">A conexão por QR Code está disponível. A opção Meta/Cloud API não está liberada para esta organização na licença atualmente reconhecida pelo FeliTalk.</p>
            @else
                <p style="margin:7px 0 0;color:#475569;line-height:1.55;">Nenhum provider de WhatsApp está liberado para esta organização na licença atualmente reconhecida pelo FeliTalk.</p>
            @endif
            @if($metaAllowed)
                @include('settings.whatsapp-instances.partials.meta-channel-name')
            @endif
            <div id="metaSignupStatus" role="status" style="font-size:13px;color:#475569;margin-top:8px;"></div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            @if($metaAllowed)<button type="button" id="metaSignupButton" class="btn-primary-erpro"><i class="bi bi-facebook"></i> Conectar com a Meta</button>@endif
            @if($evolutionAllowed)<button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal" data-connection-intent="add"><i class="bi bi-qr-code"></i> Adicionar canal por QR Code</button>@endif
            @if(!$metaAllowed && !$evolutionAllowed)<span class="badge-erpro badge-gray">Sem provider contratado</span>@endif
        </div>
    </div>
</div>

<div id="whatsappInstancesTableBlock" class="erpro-card table-responsive-erpro">
    @if($instances->isEmpty())
        <div style="text-align:center;padding:48px 0;color:#9ca3af;">
            <i class="bi bi-phone" style="font-size:34px;display:block;margin-bottom:12px;opacity:.5;"></i>
            <p style="font-size:14px;color:#64748b;">Você ainda não conectou um número. Use o botão “Começar conexão” acima.</p>
        </div>
    @else
        <div class="ft-desktop-records"><table class="table erpro-table js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
            <thead>
                <tr>
                    <th>Canal</th>
                    <th>Número</th>
                    <th>Situação</th>
                    <th>Disponível para atendimento</th>
                    <th class="no-sort" style="width:190px;">Ações</th>
                </tr>
            </thead>
            <tbody>
                @foreach($instances as $instance)
                    <tr>
                        <td>
                            <div style="font-weight:700;color:#111827;">{{ $instance->name }}</div>
                            <div style="font-size:12px;color:#64748b;">{{ $instance->isCloudApiProvider() ? 'Conexão oficial' : 'Conexão pelo celular' }}</div>
                        </td>
                        <td>@include('settings.whatsapp-instances.partials.phone-number')</td>
                        <td>
                            <span class="badge-erpro {{ $instance->status === 'connected' ? 'badge-green' : ($instance->status === 'error' ? 'badge-red' : 'badge-gray') }}">
                                {{ ['connected' => 'Conectado', 'pending' => 'Pendente', 'awaiting_pairing' => 'Aguardando celular', 'disconnected' => 'Desconectado', 'error' => 'Precisa de atenção'][$instance->status] ?? 'Em configuração' }}
                            </span>
                        </td>
                        <td>
                            <span class="badge-erpro {{ $instance->is_active ? 'badge-green' : 'badge-gray' }}">
                                {{ $instance->is_active ? 'Sim' : 'Não' }}
                            </span>
                        </td>
                        <td>
                            @include('settings.whatsapp-instances.partials.instance-actions')
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        <div class="ft-mobile-records" aria-label="Canais do WhatsApp">
            @foreach($instances as $instance)
                <article class="ft-mobile-record-card">
                    <header><strong>{{ $instance->name }}</strong><span class="ft-mobile-record-status">{{ ['connected' => 'Conectado', 'pending' => 'Pendente', 'awaiting_pairing' => 'Aguardando celular', 'disconnected' => 'Desconectado', 'error' => 'Precisa de atenção'][$instance->status] ?? 'Em configuração' }}</span></header>
                    <div>@include('settings.whatsapp-instances.partials.phone-number')</div>
                    <details><summary>Ver canal e ações</summary><div class="ft-mobile-record-details">
                        <p><strong>Tipo:</strong> {{ $instance->isCloudApiProvider() ? 'Conexão oficial' : 'Conexão pelo celular' }}</p>
                        <p><strong>Disponível para atendimento:</strong> {{ $instance->is_active ? 'Sim' : 'Não' }}</p>
                        @include('settings.whatsapp-instances.partials.instance-actions')
                    </div></details>
                </article>
            @endforeach
        </div>
        <div style="margin-top:14px;">
            {{ $instances->links() }}
        </div>
    @endif
</div>
<details class="erpro-card" style="margin-top:14px;">
    <summary style="cursor:pointer;font-weight:700;color:#475569;">Opções para suporte técnico</summary>
    <p style="font-size:13px;color:#64748b;margin:12px 0;">Use somente com orientação da equipe FeliTalk para integrações legadas ou configurações especiais.</p>
    <a href="{{ route('settings.whatsapp-instances.create') }}" class="btn-outline-erpro"><i class="bi bi-sliders"></i> Abrir configuração técnica</a>
</details>

@if($evolutionAllowed)@include('settings.whatsapp-instances.partials.qr-onboarding')@endif
@endsection

@if($metaAllowed)
@push('scripts')
<script src="{{ asset('js/meta-embedded-signup.js') }}?v={{ filemtime(public_path('js/meta-embedded-signup.js')) }}" data-organization-id="{{ auth()->user()?->organization_id }}" data-configuration-url="{{ route('settings.whatsapp.meta.configuration') }}" data-diagnostics-url="{{ route('settings.whatsapp.meta.diagnostics') }}" data-connect-url="{{ route('settings.whatsapp.meta.connect') }}"></script>
@endpush
@endif
