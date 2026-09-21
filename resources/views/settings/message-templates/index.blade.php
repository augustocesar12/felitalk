@extends('layouts.painel')
@section('title', 'Automação e mensagens')

@section('content')
<div class="page-header">
    <div>
        <h1>Automação e mensagens</h1>
        <p>
            @if($limitedDepartmentManagerAccess)
                Cadastre modelos manuais do seu departamento para agilizar respostas no WhatsApp.
            @else
                Cadastre modelos reutilizaveis para WhatsApp e e-mail. Templates com chave de sistema substituem textos automaticos do portal.
            @endif
        </p>
    </div>
    <a href="{{ route('settings.message-templates.create') }}" class="btn-primary-erpro">
        <i class="bi bi-plus-lg"></i> Novo template
    </a>
</div>

<div class="erpro-card table-responsive-erpro ft-desktop-records" style="margin-bottom:16px;">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="15">
        <thead>
            <tr>
                <th>Template</th>
                <th>Escopo</th>
                <th>Canal</th>
                <th>Chave de sistema</th>
                <th>Categoria</th>
                <th>Status</th>
                <th>Usos</th>
                <th class="no-sort">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @foreach($templates as $template)
                <tr>
                    <td>
                        <strong>{{ $template->name }}</strong>
                        @if($template->subject)
                            <div style="font-size:12px;color:#6b7280;">{{ $template->subject }}</div>
                        @endif
                    </td>
                    <td>{{ $template->department?->name ?: 'Organizacao inteira' }}</td>
                    <td>{{ \App\Models\MessageTemplate::channelLabel($template->channel) }}</td>
                    <td>{{ $template->system_key ?: 'Uso manual/futuro' }}</td>
                    <td>{{ $template->category ?: '-' }}</td>
                    <td>
                        <span class="badge-erpro {{ $template->is_active ? 'badge-green' : 'badge-gray' }}">
                            {{ $template->is_active ? 'Ativo' : 'Inativo' }}
                        </span>
                    </td>
                    <td>{{ $template->usages_count }}</td>
                    <td>
                        <a href="{{ route('settings.message-templates.edit', $template) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                            <i class="bi bi-pencil"></i> Editar
                        </a>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<div class="ft-mobile-records" aria-label="Modelos de mensagem">
    @forelse($templates as $template)
        <article class="ft-mobile-record-card">
            <header><strong>{{ $template->name }}</strong><span class="ft-mobile-record-status">{{ $template->is_active ? 'Ativo' : 'Inativo' }}</span></header>
            <p>{{ \App\Models\MessageTemplate::channelLabel($template->channel) }} · {{ $template->department?->name ?: 'Organização inteira' }}</p>
            <details><summary>Ver detalhes</summary><div class="ft-mobile-record-details">
                @if($template->subject)<p><strong>Assunto:</strong> {{ $template->subject }}</p>@endif
                <p><strong>Chave de sistema:</strong> {{ $template->system_key ?: 'Uso manual/futuro' }}</p>
                <p><strong>Categoria:</strong> {{ $template->category ?: 'Não definida' }}</p>
                <p><strong>Usos:</strong> {{ $template->usages_count }}</p>
                <a class="btn-outline-erpro" href="{{ route('settings.message-templates.edit', $template) }}">Editar modelo</a>
            </div></details>
        </article>
    @empty <div class="ft-empty-state">Nenhum modelo de mensagem cadastrado.</div> @endforelse
</div>

@unless($limitedDepartmentManagerAccess)
    <div class="erpro-card">
        <h2 style="font-size:16px;font-weight:800;margin-bottom:8px;">Templates de sistema disponiveis</h2>
        <p style="font-size:13px;color:#64748b;margin-bottom:14px;">Use essas chaves para vincular automaticamente um template aos envios do portal.</p>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;">
            @foreach($systemTemplates as $key => $template)
                <div style="border:1px solid #e5e7eb;border-radius:12px;padding:14px;background:#f8fafc;">
                    <strong style="display:block;">{{ $template['name'] }}</strong>
                    <div style="font-size:12px;color:#64748b;margin-top:4px;">{{ \App\Models\MessageTemplate::channelLabel($template['channel']) }} - {{ $template['category'] ?? 'Sistema' }}</div>
                    <code style="display:block;margin-top:8px;font-size:12px;">{{ $key }}</code>
                    <a href="{{ route('settings.message-templates.create', ['system_key' => $key]) }}" class="btn-outline-erpro" style="margin-top:12px;padding:6px 10px;font-size:12px;">
                        Criar a partir deste
                    </a>
                </div>
            @endforeach
        </div>
    </div>
@endunless
@endsection
