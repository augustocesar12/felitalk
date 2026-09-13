@extends('layouts.platform')
@section('title', 'Guia de operação n8n')
@section('description', 'Como configurar, testar, ativar, acompanhar e reverter uma automação por cliente.')
@section('content')
<div class="toolbar"><a href="{{ route('platform.automations') }}">← Voltar às automações</a><a class="button secondary" href="{{ route('platform.organizations') }}">Escolher empresa</a></div>

<section class="panel help-box">
    <h2>Visão geral</h2>
    <p>O FeliTalk envia eventos ao n8n por webhook. O n8n decide o que fazer e, quando necessário, chama a API do FeliTalk usando uma credencial exclusiva do cliente.</p>
    <div class="operation-flow" aria-label="Fluxo da integração">
        <span>1. Cliente envia mensagem</span><b>→</b><span>2. FeliTalk registra o evento</span><b>→</b><span>3. n8n recebe e processa</span><b>→</b><span>4. n8n chama a API</span><b>→</b><span>5. FeliTalk envia a resposta</span>
    </div>
</section>

<section class="panel">
    <h2>Conceitos importantes</h2>
    <div class="help-grid">
        <article><h3>Host autorizado</h3><p>Domínio que pode receber eventos. É uma proteção contra envio de dados para endereços não aprovados. Exemplo: <code>n8n.empresa.com</code>.</p></article>
        <article><h3>Motor interno</h3><p>O próprio FeliTalk executa as regras automáticas. É o modo seguro para configurar e testar a integração.</p></article>
        <article><h3>Motor externo</h3><p>Para mensagens recebidas, o n8n assume o fluxo. Só ative depois que o webhook estiver validado.</p></article>
        <article><h3>Receptor ou webhook</h3><p>URL de produção do workflow n8n que recebe um evento. Cada receptor escolhe um evento ou <code>*</code> para todos.</p></article>
        <article><h3>Segredo HMAC</h3><p>Segredo compartilhado usado para provar que o evento veio do FeliTalk e não foi alterado. Não é a credencial da API.</p></article>
        <article><h3>Credencial da API</h3><p>Client ID e Secret usados pelo n8n para consultar conversas, responder ou criar oportunidades. São exclusivos de uma empresa.</p></article>
        <article><h3>Idempotency-Key</h3><p>Identificador único enviado em cada comando. Impede respostas ou oportunidades duplicadas quando o n8n repetir uma execução.</p></article>
        <article><h3>Permissões mínimas</h3><p>Conceda apenas o necessário: leitura, envio de mensagens e/ou criação de oportunidades.</p></article>
    </div>
</section>

<section class="panel">
    <h2>Sequência segura de implantação</h2>
    <ol class="guide-steps">
        <li><strong>Autorize o host.</strong> Em Automações, informe somente o domínio do n8n, sem protocolo, porta, caminho ou barra.</li>
        <li><strong>Habilite o módulo no cliente.</strong> Na empresa, marque “Disponibilizar automações avançadas” e mantenha o motor Interno. Se houver licença ERPro, o módulo deve vir da licença.</li>
        <li><strong>Prepare o workflow.</strong> Crie um Webhook do tipo POST no n8n e use sua URL de produção. Não use a URL temporária de teste em produção.</li>
        <li><strong>Defina o segredo HMAC.</strong> Gere uma sequência aleatória de pelo menos 32 caracteres e configure o mesmo valor no FeliTalk e no cofre de credenciais do n8n.</li>
        <li><strong>Cadastre o receptor.</strong> Comece por <code>message.received</code>. Deixe <code>*</code> apenas para workflows que realmente tratam todos os eventos.</li>
        <li><strong>Crie a credencial da API.</strong> Copie o Secret imediatamente. O sistema armazena somente o hash e não poderá mostrá-lo novamente.</li>
        <li><strong>Teste sem responder.</strong> Envie uma mensagem real, confira assinatura, <code>event_id</code>, empresa e conversa; responda HTTP 2xx somente após o n8n registrar o evento de forma durável.</li>
        <li><strong>Teste um comando controlado.</strong> Faça uma consulta ou crie uma oportunidade de teste. Para resposta WhatsApp, confirme antes que o número e a conversa sejam de homologação.</li>
        <li><strong>Ative o motor externo.</strong> Somente depois dos testes, selecione Externo / n8n. A partir daí a resposta automática local deixa de processar novas mensagens recebidas.</li>
        <li><strong>Monitore as primeiras execuções.</strong> Confira entregas, falhas, execuções do n8n e mensagens enviadas antes de liberar o fluxo em escala.</li>
    </ol>
</section>

<section class="panel">
    <h2>Evento entregue ao n8n</h2>
    <p>O corpo usa <code>schema_version: 1</code>. Campos técnicos do provedor WhatsApp e credenciais nunca são enviados.</p>
<pre class="code-sample"><code>{
  "schema_version": 1,
  "event_id": "uuid-do-evento",
  "type": "message.received",
  "organization_id": 2,
  "conversation_id": 123,
  "occurred_at": "2026-09-06T20:30:00Z",
  "data": {
    "id": 456,
    "body": "Mensagem do cliente",
    "message_type": "text",
    "direction": "inbound",
    "status": "received",
    "contact_phone": "5511999999999"
  }
}</code></pre>
    <p class="field-hint"><strong>Cabeçalhos:</strong> <code>X-FeliTalk-Event-Id</code>, <code>X-FeliTalk-Timestamp</code> e <code>X-FeliTalk-Signature</code>.</p>
    <p class="field-hint">Valide <code>HMAC-SHA256(timestamp + '.' + corpo HTTP original)</code>, compare em tempo constante e rejeite timestamps com mais de cinco minutos. Não reconstrua o JSON antes de conferir a assinatura.</p>
</section>

<section class="panel">
    <h2>API disponível para o workflow</h2>
    <p>Base: <code>{{ $applicationUrl }}/api/v1/integrations</code>. Envie <code>X-Client-Id</code> e <code>Authorization: Bearer SEU_SECRET</code> em todas as requisições.</p>
    <div class="table-scroll"><table><thead><tr><th>Método e rota</th><th>Finalidade</th><th>Permissão</th></tr></thead><tbody>
        <tr><td><code>GET /capabilities</code></td><td>Confere empresa, permissões e módulos efetivos.</td><td>Credencial ativa</td></tr>
        <tr><td><code>GET /conversations/{id}</code></td><td>Consulta estado, setor e atendente atual.</td><td><code>read</code></td></tr>
        <tr><td><code>GET /conversations/{id}/messages?after_id=0</code></td><td>Lista até 100 mensagens posteriores ao ID informado.</td><td><code>read</code></td></tr>
        <tr><td><code>POST /commands</code></td><td>Envia mensagem ou cria oportunidade.</td><td><code>messages:send</code> ou <code>crm:write</code></td></tr>
    </tbody></table></div>
<pre class="code-sample"><code>POST {{ $applicationUrl }}/api/v1/integrations/commands
X-Client-Id: CLIENT_ID_DO_CLIENTE
Authorization: Bearer SECRET_DO_CLIENTE
Idempotency-Key: EVENT_ID:reply
Content-Type: application/json

{"type":"message.send","conversation_id":123,"body":"Recebemos sua solicitação."}</code></pre>
    <p class="field-hint">HTTP 202 significa “aceito na fila”, não “entregue no WhatsApp”. Reutilizar a mesma Idempotency-Key com o mesmo corpo retorna o resultado anterior; com outro corpo retorna 409.</p>
</section>

<div class="split">
    <section class="panel"><h2>Rollback imediato</h2><ol class="guide-steps"><li>Na empresa, altere o motor para <strong>Interno</strong>.</li><li>Salve e confirme que novas mensagens voltaram às regras locais.</li><li>Desative o receptor para interromper novas entregas ao n8n.</li><li>Investigue as execuções pendentes antes de reativar.</li></ol><p class="field-hint">Excluir ou desativar o último receptor de mensagens enquanto o motor está externo restaura o motor interno automaticamente.</p></section>
    <section class="panel"><h2>Rotação ou vazamento de credencial</h2><ol class="guide-steps"><li>Marque “Gerar novo segredo”.</li><li>Salve e copie o segredo exibido uma única vez.</li><li>Atualize imediatamente o cofre do n8n.</li><li>Reative e teste o workflow.</li></ol><p class="field-hint">A rotação invalida o segredo anterior imediatamente. Em incidente, desmarque “Credencial ativa” antes de investigar.</p></section>
</div>

<section class="panel">
    <h2>Diagnóstico rápido</h2>
    <div class="table-scroll"><table><thead><tr><th>Sintoma</th><th>Verificar</th></tr></thead><tbody>
        <tr><td>URL recusada</td><td>HTTPS, domínio autorizado e URL de produção do n8n.</td></tr>
        <tr><td>Assinatura inválida</td><td>Mesmo segredo HMAC, corpo bruto original e timestamp recebido.</td></tr>
        <tr><td>401 na API</td><td>Client ID, Bearer Secret, credencial ativa e segredo não rotacionado.</td></tr>
        <tr><td>403 na API</td><td>Permissão necessária e módulo do cliente.</td></tr>
        <tr><td>404 em conversa</td><td>O ID precisa pertencer à mesma empresa da credencial.</td></tr>
        <tr><td>409 em comando</td><td>A mesma Idempotency-Key foi reutilizada com conteúdo diferente.</td></tr>
        <tr><td>422 em mensagem</td><td>Conversa com instância WhatsApp ativa e campos obrigatórios.</td></tr>
        <tr><td>Evento repetido</td><td>Deduplicar persistentemente pelo <code>event_id</code> no n8n.</td></tr>
        <tr><td>Entrega com falha</td><td>Disponibilidade do n8n, certificado TLS, resposta HTTP e tempo limite.</td></tr>
    </tbody></table></div>
</section>
@endsection
