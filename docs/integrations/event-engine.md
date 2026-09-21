# Atendimento por eventos e integracoes

## Implantacao local

Requer PHP 8.3+, MySQL do Laragon iniciado e migracoes anteriores aplicadas.
Execute `powershell -File scripts/start-event-engine.ps1` na pasta do projeto.
O script aplica somente a nova migracao e inicia um processo PHP oculto. O processo precisa ser reiniciado depois de alteracoes no codigo ou reinicio do Windows.
Consulte `php artisan messaging:status` e `storage/logs/event-engine.stderr.log`.
`php artisan messaging:probe` registra um evento interno de diagnostico, sem conversa, envio WhatsApp ou webhook; o worker deve marca-lo como completed.

Em producao: aplicar as migracoes e supervisionar `php artisan queue:work rabbitmq --queue=events,realtime,automations,default,transcriptions --timeout=180 --tries=1`; executar o scheduler Laravel a cada minuto. Use cache compartilhado para locks entre servidores. O RabbitMQ deve possuir usuario e vhost exclusivos para o FeliTalk, filas duraveis e heartbeat ativo. Consulte `docs/operations/rabbitmq-reverb.md`.

## Contrato e comportamento

Recebimento Evolution Go/Cloud API valida e salva contato, conversa, mensagem e evento na mesma transacao. Regras existentes passam ao consumidor `IncomingMessageProcessor`. O envio de texto e anexo pelo painel e pelo atendimento incorporado cria evento duravel; o worker usa o provedor associado a conversa. Comandos de negocio e respostas internas existentes continuam em seus servicos, executados dentro do processamento do evento recebido quando aplicavel. Nao houve migracao das regras comerciais para workflows n8n.

A interface recebe avisos em tempo real pelo Laravel Reverb e Laravel Echo, usando canais privados por empresa e conversa. O navegador busca o conteudo autorizado pela rota HTTP existente. Polling de baixa frequencia permanece apenas como contingencia de reconexao.
Com o motor ativo, mensagens ja enfileiradas nao podem ser editadas/removidas; mensagens com falha explicita continuam editaveis. Isso impede a alteracao do conteudo enquanto o worker o envia.

Eventos publicados nesta entrega: `message.received`, `message.send_requested` (interno), `message.sent`, `message.failed`, `message.status_changed` e `opportunity.created` (comando da API). Outros eventos do historico da conversa nao sao automaticamente publicados.

Tabelas: domain_events e a outbox duravel; event_deliveries registra cada assinatura; integration_commands evita repeticao de comandos; organization_licenses guarda credenciais criptografadas e permissoes remotas. O historico atual e preservado.

Registro de evento e envio externo nao equivalem a exactly-once. Cada consumidor deve deduplicar event_id. Comandos devem usar Idempotency-Key. Ordem de efeitos internos e serializada por empresa/conversa. Entregas HTTP podem chegar fora de ordem; o consumidor precisa considerar occurred_at e consultar o estado atual.

Falhas HTTP das automacoes recebem ate seis tentativas, com espera crescente, sem repetir regras internas. Eventos internos com falha param a sequencia da conversa ate revisao: `php artisan messaging:status`; apos verificar efeitos parciais, `php artisan messaging:resolve ID skip` ou `retry`. Nunca repetir cegamente pagamentos ou envios. Envio interrompido apos chamar o provedor permanece `sending` e requer reconciliacao; nao se promete reenvio automatico seguro quando o provedor nao oferece idempotencia. O modo `EVENT_ENGINE_ENABLED=false` retorna ao caminho sincronico para novas mensagens, mas eventos ja pendentes exigem drenagem/revisao antes de desligar workers.

## Preparar ERPro

Implementacao inspecionada: erpro/app/Http/Controllers/Api/AppLicenseController.php, routes/api.php e Platform/ManagedAppController.php. Ja existem POST /api/licensing/activate, /validate e /heartbeat. A validacao recebe app_slug, license_key, installation_uuid, domain/base_url e autentica X-ERPRO-CLIENT-ID e X-ERPRO-CLIENT-SECRET. Retorna valid, tenant.id, app.slug, installation.uuid e license.modules.

O catalogo correto para esta integracao e **ManagedApp/module_catalog e TenantAppLicenseModule**, nao a lista de modulos internos do ERP. O plano serve como nome comercial; autorizacao usa os slugs retornados em license.modules. ManagedAppController copia os modulos do plano para a licenca ao salvar; mudar o plano no catalogo nao demonstra propagacao automatica para licencas ja emitidas. Ao alterar a contratacao, atualizar/salvar tambem a licenca.

1. Cadastrar FeliTalk como aplicativo gerenciado (slug sugerido felitalk) no ERPro.
2. Cadastrar os modulos com os mesmos slugs de config/product.php: conversations, contacts, crm, attachments, automation_advanced etc. Usar module_map em config/event_engine.php se o catalogo remoto tiver nomes diferentes.
3. Criar licenca e instalacao por empresa FeliTalk, com o dominio APP_URL autorizado. tenant do ERPro e organization_id do FeliTalk sao identificadores diferentes.
4. Aplicar a configuração de licensing descrita em `docs/FELITALK_SAAS_ACTIVATION.md`.
5. Executar `php artisan erpro:bind ORGANIZATION_ID ERPRO_TENANT_ID felitalk INSTALLATION_UUID`. Client ID, secret e license key sao solicitados interativamente; segredos nao aparecem no terminal.
6. Consultar `php artisan erpro:sync --organization=ID` e GET capabilities.

Enquanto nao existir vinculo, a empresa usa o plano local existente. Depois do vinculo, todas as verificacoes hasFeature usam ERPro, inclusive as essenciais; a licenca precisa incluir conversations para permitir envio. Cache de 15 minutos; indisponibilidade transitoria aceita somente a ultima validacao positiva por ate 24h, limitada pela expiracao/graca remota. Negacao explicita invalida imediatamente na proxima consulta. Nao ha webhook de revogacao instantanea nesta entrega. Credenciais sao isoladas por empresa e criptografadas com APP_KEY; incluir a chave no backup seguro.

Pontos encontrados para evoluir no ERPro: evaluateLicense nao verifica starts_at futuro nem is_active do aplicativo/tenant; o contrato atual nao devolve limites numericos de usuarios, canais e consumo. A ponta implementada respeita valid/modulos; esses controles adicionais precisam ser incorporados no ERPro antes de depender deles comercialmente. Nenhum arquivo do ERPro foi alterado.

Contabil e ConstruApp ja possuem config/erpro.php com o mesmo contrato. Para conversar com FeliTalk, cada backend deve ter uma IntegrationApplication por empresa, usando a API abaixo. Nao reutilizar credenciais de licenciamento como credenciais de mensagens. Incorporacao do atendimento existente continua em /api/v1/embed/sessions.

## Integracoes n8n, Contabil e ConstruApp

Criar aplicacao: `php artisan integrations:create ORGANIZATION_ID "n8n" https://seu-n8n`.
Guardar o segredo exibido uma unica vez no cofre de credenciais do backend/n8n.
Dar somente as permissoes necessarias:

```
php artisan integrations:grant CLIENT_ID messages:send
php artisan integrations:grant CLIENT_ID crm:write
```

Autenticacao em todas as rotas: X-Client-Id e Authorization: Bearer SECRET. organization_id deriva da credencial, nunca do corpo.

| Metodo e rota | Uso |
|---|---|
| GET /api/v1/integrations/capabilities | Empresa autenticada, permissoes e modulos efetivos |
| GET /api/v1/integrations/conversations/ID | Estado atual, setor e atendente; consultar antes de automatizar uma resposta |
| GET /api/v1/integrations/conversations/ID/messages?after_id=0 | Ate 100 mensagens, sem payload tecnico |
| POST /api/v1/integrations/commands | Enviar texto ou criar oportunidade |

Envio (header Idempotency-Key: EVENT_ID:reply):

```json
{"type":"message.send","conversation_id":123,"body":"Recebemos sua solicitacao."}
```

Resposta HTTP 202 significa aceito na fila, nao entregue ao WhatsApp.
Oportunidade (value em centavos; Idempotency-Key: EVENT_ID:opportunity):

```json
{"type":"opportunity.create","conversation_id":123,"title":"Interesse comercial","value":150000}
```

Chave repetida retorna o mesmo resultado; chave repetida com outro corpo retorna 409. Conversa de outra empresa retorna 404; permissao/modulo ausente retorna 403. IDs devem vir de eventos autenticados ou consultas autorizadas. O mesmo contrato atende qualquer sistema externo. Limite inicial: 60 requisicoes/minuto pela middleware de throttle existente.

## Entregar eventos ao n8n

O fluxo normal de configuração é feito no Super Admin:

1. Em **Automações**, autorizar o host exato do n8n. HTTPS é obrigatório.
2. Em **Empresas > cliente**, cadastrar um receptor, escolher os eventos e informar o segredo HMAC.
3. Na mesma tela, criar uma credencial de API exclusiva do cliente e conceder somente `read`, `messages:send` e/ou `crm:write`, conforme o workflow precisar.
4. Testar o receptor com o motor interno e, somente depois, alterar o motor do cliente para **Externo / n8n**.

O segredo da API é exibido uma única vez. O segredo HMAC fica criptografado no banco e pode ser substituído sem ser revelado. Alterações ficam registradas na auditoria da plataforma. Remover o último receptor ativo de `message.received` restaura automaticamente o fluxo interno.

`AUTOMATION_WEBHOOK_HOSTS=seu-n8n.example.com` continua disponível como política adicional do ambiente. Os hosts do ambiente e do Super Admin são combinados. Para operação emergencial por terminal, ainda é possível assinar:

```
php artisan automations:subscribe ORGANIZATION_ID message.received https://seu-n8n.example.com/webhook/felitalk
```

O comando pede um segredo compartilhado HMAC. A empresa precisa de automation_advanced. A troca emergencial também pode ser feita com `php artisan automations:engine ORGANIZATION_ID external`; `internal` restaura as regras locais. Cada cliente possui motor, receptores, credenciais e permissões independentes.

Envelope schema_version=1: event_id, type, organization_id, conversation_id, occurred_at e data. Mensagens incluem apenas id, body, message_type, direction, status, contact_phone; nunca chaves do provedor. O receptor deve validar HMAC-SHA256 de `X-FeliTalk-Timestamp + '.' + corpo HTTP original` com o segredo da empresa, comparacao em tempo constante e tolerancia de 5 minutos. Deduplicar event_id persistentemente e responder 2xx somente apos aceite duravel. Nao reserializar JSON antes de verificar assinatura. Desabilitar redirects no receptor/proxy e restringir acessos ao editor.

Na primeira integracao, usar workflow de teste sem envio, depois criar oportunidade via API com event_id como chave. Integracoes externas devem usar credenciais fixadas a empresa do workflow, nao construir credenciais a partir de um tenant_id livre.

Validacao local em testes usa banco SQLite em memoria e HTTP simulado; conexoes reais dependem do MySQL, URLs e credenciais das instalacoes.
