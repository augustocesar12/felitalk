@extends('layouts.platform')
@section('title', 'Automações')
@section('description', 'Políticas globais para conexões com n8n e outros receptores de eventos.')
@section('content')
<div class="toolbar"><a class="button secondary" href="{{ route('platform.automations.guide') }}">Abrir guia completo de operação</a></div>
<div class="cards"><div class="card"><span>Receptores em produção</span><strong>{{ $operations['production_receivers'] }}</strong><small>Ativos e publicados</small></div><div class="card"><span>Sucesso em 24 horas</span><strong>{{ $operations['success_rate'] === null ? '—' : number_format($operations['success_rate'],1,',','.').'%' }}</strong><small>Entregues entre entregas finalizadas</small></div><div class="card"><span>Alertas ativos</span><strong>{{ $operations['open_alerts'] }}</strong><small><a href="{{ route('platform.automations.deliveries') }}">Abrir central operacional</a></small></div><div class="card"><span>Workers</span><strong style="font-size:16px">Eventos: {{ $operations['event_worker'] ? \Illuminate\Support\Carbon::parse($operations['event_worker'])->diffForHumans() : 'sem sinal' }}</strong><small>Automações: {{ $operations['automation_worker'] ? \Illuminate\Support\Carbon::parse($operations['automation_worker'])->diffForHumans() : 'sem sinal' }}</small></div></div>
<section class="panel help-box">
    <h2>Para que serve esta tela?</h2>
    <p>Aqui você define quais servidores n8n podem receber dados do FeliTalk. Esta é uma autorização global de segurança; os fluxos, URLs, eventos e credenciais continuam sendo configurados separadamente dentro de cada empresa.</p>
</section>
<section class="panel">
    <h2>Hosts n8n autorizados</h2>
    <p>Informe um domínio por linha, sem protocolo ou caminho. Apenas endpoints HTTPS nesses hosts poderão receber dados dos clientes.</p>
    <form method="POST" action="{{ route('platform.automations.hosts') }}" class="stack-form">@csrf @method('PUT')
        <label for="hosts">Hosts administrados na plataforma <span class="hint" title="Host é somente o domínio do servidor. Não informe https://, caminho do webhook ou curinga." aria-label="Ajuda: informe somente o domínio, sem protocolo ou caminho">?</span></label>
        <textarea id="hosts" name="hosts" rows="7" placeholder="n8n.suaempresa.com">{{ old('hosts', implode("\n", $databaseHosts)) }}</textarea>
        <small class="field-hint">Exemplo correto: <code>n8n.suaempresa.com</code>. Exemplo incorreto: <code>https://n8n.suaempresa.com/webhook/cliente</code>.</small>
        <button type="submit">Salvar hosts autorizados</button>
    </form>
</section>
<div class="split">
    <section class="panel"><h2>Política efetiva</h2><p>Lista combinada entre a plataforma e a configuração do ambiente.</p><p class="tag-list">@forelse($effectiveHosts as $host)<span class="badge neutral">{{ $host }}</span>@empty Nenhum host autorizado. @endforelse</p></section>
    <section class="panel"><h2>Definidos no ambiente</h2><p>Estes hosts continuam válidos e só podem ser removidos alterando <code>AUTOMATION_WEBHOOK_HOSTS</code>.</p><p class="tag-list">@forelse($environmentHosts as $host)<span class="badge neutral">{{ $host }}</span>@empty Nenhum host adicional no ambiente. @endforelse</p></section>
</div>

<section class="panel">
    <h2>Catálogo de perfis de automação</h2>
    <p>Modelos versionados, reutilizáveis por empresa. Nesta etapa os perfis são rascunhos de revisão: não instalam, publicam ou ativam workflows.</p>
    <form method="GET" action="{{ route('platform.automations') }}" class="stack-form">
        <label for="niche">Nicho</label>
        <select id="niche" name="niche">
            <option value="">Todos</option>
            @foreach(['barbearia'=>'Barbearia','salao'=>'Salão','manicure'=>'Manicure','contabilidade'=>'Contabilidade','escola'=>'Escola','servicos'=>'Serviços'] as $value => $label)
                <option value="{{ $value }}" @selected($automationNiche === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <button type="submit">Filtrar perfis</button>
    </form>
    @forelse($automationProfiles as $profile)
        <div style="border-top:1px solid #e5e7eb;padding:16px 0">
            <h3>{{ $profile['title'] }} <span class="badge neutral">Rascunho · {{ $profile['version'] }}</span></h3>
            <p>{{ $profile['release_notes'] }}</p>
            <p><strong>Nichos:</strong> {{ implode(', ', $profile['niches']) }}</p>
            <p><strong>Recursos necessários:</strong> {{ implode(', ', $profile['required_entitlements']) }}</p>
            <p><strong>Eventos:</strong> {{ implode(', ', $profile['events']) }}</p>
            <p><strong>Parâmetros previstos:</strong> {{ implode(', ', array_keys($profile['parameters'])) }}</p>
        </div>
    @empty
        <p>Nenhum perfil para este nicho.</p>
    @endforelse
</section>
<section class="panel">
    <h2>Agendamento compartilhado — homologação</h2>
    <p>Cadastre o mesmo receptor nas empresas, mantenha segredos HMAC individuais e use uma única credencial Bearer no n8n. O vínculo abaixo não altera o motor nem ativa o receptor.</p>
    <p>Receptor global: <code>{{ config('event_engine.shared_guided_webhook_url') ?: 'Não configurado no ambiente' }}</code></p>
    <form method="POST" action="{{ route('platform.automations.shared-guided') }}" class="stack-form">
        @csrf
        <label for="shared_organization">Empresa</label>
        <select id="shared_organization" name="organization_id" required>
            <option value="">Selecione a empresa</option>
            @foreach($templateOrganizations as $organization)
                <option value="{{ $organization->id }}">{{ $organization->name }}</option>
            @endforeach
        </select>
        <label for="shared_client">Client ID da aplicação da empresa (não o segredo)</label>
        <input id="shared_client" name="client_id" maxlength="190" autocomplete="off">
        <label for="shared_mode">Modo</label>
        <select id="shared_mode" name="mode">
            <option value="disabled">Desabilitado</option>
            <option value="shadow">Shadow — somente interpretação</option>
            <option value="operational">Operacional — após homologação</option>
        </select>
        <button type="submit">Salvar vínculo compartilhado</button>
    </form>
</section>
<section class="panel">
    <h2>Exportar candidato de agendamento para homologação</h2>
    <p>Versão 1.10.0-homologation.1. Reutiliza o fluxo versionado para barbearia, salão e manicure, com organização e aplicação técnica próprias. Não instala, publica ou ativa o workflow.</p>
    <form method="POST" action="{{ route('platform.automations.templates.service-scheduling.export') }}" class="stack-form">
        @csrf
        <label for="template_organization">Empresa</label>
        <select id="template_organization" name="organization_id" required>
            <option value="">Selecione a empresa</option>
            @foreach($templateOrganizations as $organization)
                <option value="{{ $organization->id }}" @selected((string) old('organization_id') === (string) $organization->id)>{{ $organization->name }}</option>
            @endforeach
        </select>
        <label for="template_client_id">Client ID da aplicação de integração desta empresa</label>
        <input id="template_client_id" name="client_id" maxlength="190" required value="{{ old('client_id') }}" autocomplete="off">
        <small class="field-hint">Use o identificador da aplicação cadastrada em Empresas. Não informe o segredo, token ou chave HMAC neste formulário.</small>
        <button type="submit">Gerar JSON inativo para homologação</button>
    </form>
    <p>Após importar, configure credenciais próprias no n8n, mantenha os gates desligados, teste em homologação e use o cadastro de receptores da empresa. Só publique após validação funcional e aprovação operacional.</p>
</section>
<section class="panel"><h2>Próximo passo</h2><p>Depois de autorizar o domínio, abra <a href="{{ route('platform.organizations') }}">Empresas</a>, selecione o cliente e configure módulo, receptor, credenciais e motor. Mantenha o motor interno até concluir a homologação.</p></section>
@endsection
