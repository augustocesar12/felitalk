# Auditoria técnica — Meta WhatsApp e arquitetura multiprovider

**Data:** 22/09/2026  
**Escopo:** diagnóstico, desenho arquitetural e plano incremental.  
**Fora do escopo:** implementação da Meta, migrations, mudança de schema, refatoração ampla, CRM e alteração de comportamento em produção.

## Resumo executivo

O FeliTalk já possui uma integração Meta considerável: Embedded Signup, troca de código OAuth, registro de telefone, assinatura de WABA, armazenamento criptografado, webhook de mensagens/status, envio de texto/mídia, download de mídia, testes e um adapter no núcleo canônico. A próxima fase não deve criar uma segunda integração Meta.

Também já existe uma fundação multiprovider em `app/Services/Messaging`: `MessagingProvider`, `MessagingProviderRegistry`, DTOs canônicos, `EvolutionAdapter`, `MetaCloudApiAdapter`, `IncomingMessageProcessor`, `OutboundMessageSender` e `DomainEventBus`. Ela foi introduzida principalmente no commit `86b8171` de 14/09/2026 e encapsula parte dos serviços legados.

O problema central é a adoção incompleta dessa fundação. O fluxo principal via event engine usa o registry no envio e os adapters no parsing, mas muitos controllers e services continuam injetando simultaneamente `EvolutionGoService` e `WhatsAppCloudApiService` e escolhendo com `isCloudApiProvider()`. Há ainda dois caminhos de envio: o event engine assíncrono e o caminho síncrono legado. Essa duplicidade é a maior fonte de regressão provável.

Há bloqueadores antes da ampliação da Meta:

1. webhook Meta aceita assinatura em modo **fail-open** quando não encontra App Secret;
2. mensagens inbound são persistidas antes da validação do entitlement `conversations`;
3. o envio síncrono legado e o retry automático não validam consistentemente entitlement;
4. payloads Meta em lote são reduzidos ao primeiro `entry/change/message/status`;
5. retry em timeout pode duplicar mensagem quando o resultado do provider é incerto;
6. `Phone Number ID` e credenciais Meta estão enterrados em JSON, causando busca global em memória e sem unicidade de banco;
7. o contrato canônico normaliza somente “uma mensagem”, não os vários tipos de evento exigidos por Coexistência;
8. workers/RabbitMQ/readiness ainda precisam de homologação operacional no ambiente alvo.

Conclusão: **Fase 0 — Production Hardening deve preceder novas capacidades Meta.** A arquitetura de provider já existente deve ser completada e convergida incrementalmente; não deve ser substituída por outra interface paralela.

## 1. Estado atual encontrado

### Canal e configuração

- `App\Models\WhatsappInstance` é a entidade de canal atual.
- Campos físicos principais: `organization_id`, `name`, `provider`, `instance_key`, `remote_instance_id`, `base_url`, `api_key`, `phone_number`, `status`, `provisioning_error`, `settings`, `is_active`, `last_connected_at` e `pairing_expires_at`.
- `api_key` possui cast `encrypted`.
- Configuração Meta por tenant está hoje em `whatsapp_instances.settings`, com prefixo `cloud_api_*`.
- `provider` usa `evolution_go` e `whatsapp_cloud_api`; aliases `evolution`, `meta` e `meta_cloud_api` são aceitos pelo registry.
- Estados encontrados no código: `pending`, `connected`, `disconnected`, `error`, além de `awaiting_pairing` e `expired` usados no onboarding Evolution. A validação manual de instância aceita apenas os quatro primeiros, portanto o vocabulário já é inconsistente.

### Configuração global Meta

- `App\Models\MetaEmbeddedSignupSetting` e a tabela `meta_embedded_signup_settings` guardam App ID, App Secret, Configuration ID, Business ID, System User Token, Verify Token, versão Graph e dados do número da plataforma.
- App Secret, System User Token, Verify Token e PIN têm cast encrypted.
- `MetaEmbeddedSignupService` já executa OAuth/code exchange, valida Phone Number dentro da WABA, registra o telefone, assina `/{WABA_ID}/subscribed_apps` e cria/atualiza `WhatsappInstance`.
- O fluxo grava `cloud_api_connection_mode = embedded_signup`. Esse valor representa o mecanismo de onboarding, não o modo operacional requerido (`cloud_api` ou `coexistence`); os conceitos precisam ser separados.
- Há também cadastro manual de Cloud API por tenant em `WhatsappInstanceController`. Esse caminho pede inclusive App Secret na configuração do tenant, paralelamente à configuração global da plataforma.

### Domínio de atendimento

- `Contact`, `Conversation`, `ConversationMessage`, `ConversationAttachment`, `ConversationEvent` e `Department` já carregam `organization_id`.
- Conversas e mensagens referenciam `whatsapp_instance_id`.
- `ConversationService` procura/reabre conversas sempre com filtro de organização e canal.
- `MessageService` persiste inbound/outbound, sanitiza parte das respostas e reconcilia delivery/read.
- Observers de conversa/mensagem alimentam `conversation_changes`; o frontend usa polling incremental e, opcionalmente, broadcast `ConversationChanged`.
- Departamentos continuam sendo a origem do roteamento/menu. `DepartmentSelectionService`, `KeywordRoutingService`, `InternalServiceFlowService` e serviços de menu/pagamento são acionados pelo processamento inbound.

### Núcleo canônico já existente

- `MessagingProvider`: `key`, `parseInbound`, `shouldProcessInbound`, `send`, `download`.
- `MessagingProviderRegistry`: resolve provider por chave/alias.
- `InboundMessageDTO`, `OutboundMessageDTO`, `ProviderMessageResult`, `MediaReference` e `CanonicalMessageType`.
- `EvolutionAdapter` e `MetaCloudApiAdapter` adaptam os services legados.
- `DomainEventBus` persiste eventos com deduplication key antes de enfileirar.
- `ProcessDomainEvent` processa `message.received` e `message.send_requested`.
- `IncomingMessageProcessor` executa fluxos internos após a persistência.
- `OutboundMessageSender` usa registry e marca a mensagem como `sending` antes do efeito externo.

## 2. Fluxo inbound real

### Evolution / Evolution Go

```text
POST /webhooks/evolution-go[/instance/secret]
→ middleware canonical.technical
→ EvolutionGoWebhookController::handle
→ authorizeWebhook (segredo global, segredo da rota ou api key da instância)
→ filtro de lifecycle/status/evento
→ MessagingProviderRegistry::get('evolution_go')
→ EvolutionAdapter::parseInbound
→ EvolutionGoService::parseIncomingMessage
→ resolução da WhatsappInstance ativa
→ MessageService::isDuplicate
→ DB transaction
   → ContactService::findOrCreateFromWhatsapp
   → ConversationService::findOrCreateForIncomingMessage
   → MessageService::createInboundMessage
   → ConversationService::registerMessageReceived
   → DomainEventBus::record('message.received')
→ commit
→ ProcessDomainEvent na fila events (ou dispatchSync quando event engine desabilitado)
→ IncomingMessageProcessor::process
   → valida entitlement conversations somente aqui
   → fluxo interno/departamento/eventos/vendas/pagamento/keywords
   → notificação do portal
   → captura de anexo
   → AutoReplyService
→ observers
→ conversation_changes
→ polling /conversations/sync e /messages/latest
→ frontend (e broadcast opcional)
```

Lifecycle Evolution é tratado separadamente no próprio controller e consulta `EvolutionGoProvisioningService`. Status de mensagem passa por `MessageService::syncOutboundStatusFromWebhook`.

### Meta Cloud API

```text
POST /webhooks/whatsapp-cloud-api
→ middleware canonical.technical
→ WhatsAppCloudApiWebhookController::handle
→ ramo statuses OU MessagingProviderRegistry::get('whatsapp_cloud_api')
→ MetaCloudApiAdapter::parseInbound
→ WhatsAppCloudApiService::parseIncomingMessage
→ busca da instância pelo Phone Number ID dentro de settings
→ verificação X-Hub-Signature-256
→ MessageService::isDuplicate
→ mesma transação Contact/Conversation/Message/DomainEvent
→ mesmo ProcessDomainEvent / IncomingMessageProcessor
→ mesma projeção conversation_changes
→ frontend
```

Diferenças importantes:

- a autorização Evolution ocorre antes do parsing; na Meta, a assinatura ocorre depois do parsing e da resolução da instância;
- Meta considera somente o primeiro `entry[0].changes[0].value.messages[0]` ou `statuses[0]`;
- assinatura Meta é aceita sem validação quando nenhum App Secret é resolvido;
- não há tratamento de `smb_message_echoes`, `history` ou `smb_app_state_sync`.

## 3. Fluxo outbound real

### Caminho do painel

```text
POST /conversations/{conversation}/messages ou /attachments
→ middleware auth + verified + tenant
→ ConversationMessageController
→ ConversationPermissionService::canReply
→ validação e renderização de variáveis
→ MessageService::createOutboundMessage/createOutboundMediaMessage (status pending)
→ recordSendEvent
```

Com `EVENT_ENGINE_ENABLED=true`:

```text
→ DomainEventBus::record('message.send_requested')
→ ProcessDomainEvent (events)
→ OutboundMessageSender
→ claim pending → sending
→ MessagingProviderRegistry::forInstance
→ EvolutionAdapter ou MetaCloudApiAdapter
→ service legado sendText/sendAttachment
→ MessageService::markAsSent/markAsFailed
→ DomainEventBus::record(message.sent/message.failed)
→ observers/conversation_changes
→ frontend/status webhook posterior
```

Com event engine desabilitado:

```text
→ ConversationMessageController::sendThroughProvider
→ if isCloudApiProvider
     WhatsAppCloudApiService
   else
     EvolutionGoService
→ markAsSent/markAsFailed
→ OutboundMessageRetryService em falha elegível
```

Há outros envios diretos fora desse caminho: `AutoReplyService`, `DepartmentSelectionService`, `InternalServiceFlowService`, `TransferNotificationService`, `PaymentFlowService`, `SalesMenuService`, `EventSalesFlowService`, `EventCartService`, `TicketController` e trechos de `ConversationController`.

## 4. Acoplamento com Evolution e Meta

### Baixo

- `EvolutionAdapter` e `MetaCloudApiAdapter`: acoplamento intencional na borda.
- `AppServiceProvider`: registro explícito de adapters.
- `MessagingProviderRegistry`: aliases de chave.
- `WhatsappInstance::isEvolutionProvider/isCloudApiProvider`: aceitável temporariamente no modelo de canal, desde que não se espalhe.
- Controllers específicos de webhook/onboarding: devem conhecer seu provider na borda.

### Médio

- `WhatsAppCloudApiWebhookController` e `EvolutionGoWebhookController`: usam registry para mensagem, mas ainda mantêm normalização/status/lifecycle e muito código legado duplicado.
- `WhatsappInstanceController`: provider-specific test/configuration e cadastro manual Meta.
- `ConversationAttachmentService`: escolhe provider diretamente para download de mídia, embora `MessagingProvider::download` já exista.
- `OutboundMessageRetryService`: contém bifurcação de provider e texto de erro Evolution mesmo para Meta.
- `ConversationController`: status/provisioning Evolution e vários envios diretos.
- `OnboardingManager`: diagnóstico distingue Cloud API diretamente; aceitável na camada de conexão, mas precisa de estado canônico.

### Alto

- `ConversationMessageController::sendThroughProvider`.
- `AutoReplyService`.
- `DepartmentSelectionService`.
- `InternalServiceFlowService`.
- `TransferNotificationService`.
- `PaymentFlowService` e `SalesMenuService`.
- `EventSalesFlowService` e `EventCartService`.
- `TicketController`.

Esses componentes pertencem ao domínio do atendimento e não deveriam decidir entre Meta/Evolution. Cada novo provider hoje exigiria alterar todos eles. Um novo `if provider == meta` nesses pontos ampliaria o risco.

## 5. Riscos e bugs encontrados

### P0 — deve ser corrigido antes

1. **Webhook Meta fail-open:** `WhatsAppCloudApiWebhookController::isAuthorizedSignature` retorna `true` se não houver App Secret. Produção deve falhar fechada.
2. **Entitlement inbound tardio:** controller persiste contato/conversa/mensagem, incrementa não lidos e grava evento antes de `IncomingMessageProcessor` verificar `conversations`.
3. **Entitlement outbound inconsistente:** caminho assíncrono valida `conversations`; caminho síncrono legado não faz a mesma validação antes do provider. Retry automático também não valida licença/entitlement.
4. **Retry com resultado incerto:** timeout é considerado retryable no caminho legado. O provider pode ter aceitado a mensagem antes do timeout, gerando duplicidade. O `OutboundMessageSender` reconhece esse risco e evita retransmissão automática, mas o retry legado segue política diferente.
5. **Payload Meta em lote:** apenas o primeiro evento é processado; mensagens/status adicionais no mesmo webhook podem ser perdidos.

### P1 — alto

1. Busca Meta por Phone Number ID executa `get()` em todas as instâncias do provider e filtra JSON em PHP; não há índice/constraint física para esse identificador.
2. Unicidade cross-tenant do Phone Number ID é apenas aplicação. O cadastro manual pode produzir duplicidade; a resolução global então escolhe o primeiro registro.
3. Deduplicação inbound faz `exists()` antes do insert. A constraint `(organization_id, whatsapp_instance_id, external_message_id)` protege o banco, mas duas entregas concorrentes podem fazer uma requisição terminar em 500 em vez de resposta idempotente.
4. `ProcessDomainEvent` com `tries=1` marca evento como failed e qualquer evento anterior failed/pending bloqueia os posteriores na mesma conversa até intervenção/replay.
5. `RetryWhatsappOutboundMessage` carrega apenas `messageId`, não `organizationId`, não inicia `TenantContext` e não revalida entitlement.
6. App Secret global é duplicado para cada instância Meta, criando risco de rotação divergente.
7. `WhatsappInstance::decryptCloudApiSecret` aceita texto plano por compatibilidade; essa dívida deve ter migração/remoção planejada.
8. POST Meta não possui throttle explícito; apenas o host técnico canônico é exigido.

### P2 — médio

1. Estado de canal inconsistente entre validação e lifecycle (`pending/connected/disconnected/error/awaiting_pairing/expired`).
2. `cloud_api_connection_mode=embedded_signup` mistura onboarding com modo operacional.
3. `MetaEmbeddedSignupService::connect` escreve o espelho legado `organization.settings.onboarding_status=completed` ao conectar somente o canal, embora `organization_onboardings` seja a autoridade.
4. Controllers de webhook ainda possuem dependências e métodos privados legados não usados pelo fluxo atual, aumentando ruído e risco de divergência.
5. UI marca mensagens inbound como lidas localmente, mas nenhum provider recebe `markAsRead`.
6. Variáveis `QUEUE_MESSAGES`, `QUEUE_EVENTS`, `QUEUE_WEBHOOKS`, `QUEUE_AUTOMATION` etc. aparecem em `.env.example`, porém grande parte do código usa nomes hardcoded (`events`, `automations`, `default`). Há inclusive singular/plural divergente para automation.

## 6. Segurança e multi-tenancy

### Controles existentes e reaproveitáveis

- rotas do painel usam `auth`, `verified` e `tenant`;
- controllers de instância verificam `organization_id` e permissão administrativa;
- nonce Meta é armazenado como hash, vinculado ao onboarding da organização, expira e é single-use;
- Phone/WABA IDs são validados como dígitos no callback Embedded Signup;
- conexão confirma o Phone Number dentro da WABA autorizada;
- secrets globais usam casts encrypted; token/PIN por instância são criptografados manualmente;
- webhook Evolution falha fechado sem segredo global e suporta segredo por instância;
- ERPRO webhook possui HMAC, janela anti-replay, event ID e idempotência;
- `TenantContext` protege domain events e jobs do event engine carregam organizationId;
- logs de envio usam sufixo de telefone, IDs, classe de exceção e não registram token deliberadamente.

### Lacunas

- corrigir fail-open Meta;
- validar assinatura antes de parsing pesado sempre que tecnicamente possível;
- criar receipt/idempotency por evento provider, não somente por mensagem;
- tornar lookup de WABA/Phone Number indexado e único no banco;
- adicionar organizationId/TenantContext a todos os jobs de messaging;
- nunca guardar App Secret por tenant; usar a configuração global da aplicação;
- não persistir payload Meta/Evolution integral sem política de sanitização/retenção; atualmente `ConversationMessage.payload` recebe o payload bruto;
- separar token de acesso dos metadados operacionais e impedir serialização acidental;
- registrar hash/event ID, não credenciais, nos logs de webhook.

## 7. Entitlements

### Estado atual

- ERPRO é consumido por `ErproLicenseService`, com snapshot local, entitlements, limites, cache de 15 minutos, grace period e refresh assíncrono.
- `Organization::hasFeature` delega a `FeatureManager` ou `PlanFeatureService`.
- onboarding valida `whatsapp_meta` e `evolution` por provider.
- administração de instâncias também chama `OnboardingManager::assertProviderAllowed`.
- envio via event engine valida `conversations` em `ConversationMessageController` e novamente em `OutboundMessageSender`.
- processamento pós-persistência inbound valida `conversations` em `IncomingMessageProcessor`.

### Regra recomendada

Dois gates distintos:

1. `conversations`/`attendance`: permite o núcleo de atendimento;
2. `whatsapp_meta` ou `evolution`: permite operar o provider daquela instância.

Aplicar ambos em:

- criação/conexão/reativação do canal;
- aceitação operacional do webhook, antes de criar dados de negócio;
- criação de `message.send_requested`;
- execução do worker imediatamente antes do efeito externo;
- retry/replay manual ou automático.

Para suspensão, definir política explícita. Recomendação segura: autenticar e registrar receipt técnico do webhook, não iniciar automações nem envio, e encaminhar o evento a uma quarentena auditável ou rejeitar com política que não cause tempestade de retries da Meta. Essa decisão precisa ser contratual com ERPRO/operação; não deve ser inferida apenas no controller.

## 8. Filas, workers e readiness

### Filas reais

| Trabalho | Fila | Conexão |
|---|---|---|
| `ProcessDomainEvent` | `events` | `event_engine.connection` |
| `DeliverDomainEvent` | `automations` | `event_engine.connection` |
| `ProcessAsaasWebhook` | `payments` | default |
| retry WhatsApp, OCR e análise IA | `default` na maioria dos casos | default |
| transcrição | `services.openai.transcription_queue`, padrão `transcriptions` | default |
| captura inbound de mídia | dentro do worker de evento no fluxo novo; `afterResponse` em código legado | misto |

Templates Supervisor existentes: `felitalk-events`, `felitalk-automation`, `felitalk-background`, `felitalk-payments`, `felitalk-transcriptions`; realtime/Reverb são opcionais no perfil AJAX.

### Semântica de falha

- `ProcessDomainEvent`: 1 tentativa, timeout 120, failOnTimeout; falha fica persistida no próprio domain event e em `failed_jobs`.
- `DeliverDomainEvent`: 1 tentativa de worker, mas retry funcional persiste `available_at` e o scheduler recupera entregas.
- `OutboundMessageSender`: claim atômico `pending → sending`; crash depois do transporte exige reconciliação, não reenvio automático.
- caminho legado: até dois retries em 60s/300s para timeout/408/429/5xx.
- queue drivers têm `after_commit=true`.

### Readiness real

`ReadinessProbe` pode testar:

- database, cache e storage;
- conexão assíncrona da fila;
- heartbeat de scheduler;
- heartbeat de workers events/realtime/automation/background/payments/transcriptions;
- porta do Reverb quando exigido.

Em `production`, queue, scheduler, event worker e automation worker são obrigatórios por padrão em `config/health.php`; flags de ambiente podem sobrescrever.

Resultado local de 22/09/2026:

- `php` do PATH: 8.2.12, incompatível com Composer (requer >=8.3);
- com PHP 8.3.30 por caminho absoluto: `not_ready`;
- database: failed, pois MySQL `127.0.0.1:3306` recusou conexão;
- cache: ok;
- storage: ok;
- `.env` local: `APP_ENV=local`, `QUEUE_CONNECTION=sync`, portanto checks de queue/workers não estavam habilitados.

O relatório versionado informa HTTP 200 em produção em 14/09/2026, mas isso é evidência histórica, não comprovação do estado atual de produção. O HTTP 503 reproduzido localmente representa falha real do banco configurado, não um check cosmético. Não deve ser mascarado.

### Estabilizar antes da Meta

1. PHP 8.3 uniforme em CLI, FPM, cron, Supervisor e deploy.
2. RabbitMQ real com `QUEUE_CONNECTION=rabbitmq` e `EVENT_ENGINE_CONNECTION=rabbitmq`.
3. workers `events` e `automations` ativos e heartbeats frescos.
4. scheduler ativo.
5. failed jobs, domain events failed, mensagens `sending` e lag das filas monitorados.
6. replay operacional testado sem duplicar efeitos externos.
7. alinhar variáveis de nome de fila com o código ou remover configuração enganosa.
8. testes de falha/carga de provider em staging.

## 9. Arquitetura recomendada para múltiplos providers

Não criar uma segunda `WhatsAppProviderInterface`. Evoluir a fundação existente e aplicar ISP:

```text
Provider webhook
→ ProviderWebhookAuthenticator
→ ProviderWebhookNormalizer::normalize(payload): list<NormalizedMessagingEvent>
→ ChannelResolver
→ Inbox/receipt idempotente
→ MessagingEventHandler
→ domínio FeliTalk

Domínio FeliTalk
→ OutboundMessagingProvider::send(OutboundMessageDTO)
→ provider
```

Contratos recomendados:

1. `OutboundMessagingProvider`
   - `key()`
   - `send(OutboundMessageDTO): ProviderMessageResult`

2. `InboundWebhookNormalizer`
   - `normalize(array $payload): iterable<NormalizedMessagingEvent>`

3. `InboundMediaProvider`
   - `download(MediaReference): ?string`

4. `MessagingConnectionProvider`
   - manter separado, mas resolver por registry; hoje ele está globalmente ligado apenas a Evolution.

5. capabilities opcionais
   - `ReadReceiptProvider::markAsRead`
   - `TemplateMessagingProvider::sendTemplate`
   - `InteractiveMessagingProvider::sendInteractive`
   - `ReactionMessagingProvider::sendReaction`
   - `ProfileLookupProvider::getProfile`

`sendText/sendImage/sendDocument/sendAudio/sendVideo` não precisam ser cinco métodos obrigatórios. O DTO atual mais `CanonicalMessageType` e `MediaReference` já permite um `send` coeso. Se cada mídia ganhar opções muito diferentes, usar DTOs/capabilities específicas sem inflar o contrato base.

### Eventos normalizados

Criar uma união/enum com DTOs explícitos:

- `InboundMessageReceived` com `MediaReference` opcional;
- `OutboundMessageEchoed` para `smb_message_echoes`;
- `MessageStatusChanged`;
- `ConnectionStateChanged`;
- `HistoryBatchReceived` contendo itens normalizados e cursor/checkpoint;
- `BusinessAppStateSynced` para `smb_app_state_sync`.

`message.sent` deve continuar sendo evento de domínio criado após resposta de envio. `media.received` deve ser emitido após captura/persistência do anexo se houver consumidor real; não é necessário duplicar o evento inbound apenas porque a mensagem contém mídia.

## 10. Estrutura recomendada para Meta e Coexistência

### Reaproveitar

- `MetaEmbeddedSignupSetting` para configuração global Tech Provider;
- `MetaEmbeddedSignupService`, após separar responsabilidades;
- `MetaCloudApiAdapter` e `WhatsAppCloudApiService` como adapters legados durante a migração;
- callback e tela existentes;
- `DomainEventBus`, receipts/deduplicação e auditoria existentes;
- entidade `WhatsappInstance` como canal visível para o restante do produto.

### Separar conceitos

- `provider = meta_whatsapp` ou manter `whatsapp_cloud_api` por compatibilidade;
- `connection_mode = cloud_api | coexistence`;
- `authorization_flow = embedded_signup | manual_platform_review` se ainda necessário;
- `status = not_configured | connecting | connected | attention_required | error | disabled`;
- substatus/provider metadata separado para detalhes Meta.

### Roteamento de eventos de Coexistência

| Campo Meta | Entrada recomendada | Efeito de domínio |
|---|---|---|
| `messages` | normalizer Meta | mensagem inbound canônica |
| `statuses` | normalizer Meta | atualização de receipt/status |
| `smb_message_echoes` | normalizer Meta | outbound echo idempotente; associar ou importar sem reenviar |
| `history` | normalizer Meta + job dedicado/checkpoint | importação histórica idempotente, sem disparar auto replies |
| `smb_app_state_sync` | normalizer Meta | estado de sincronização/conexão, sem virar mensagem |

History e echoes devem carregar origem (`cloud_api`, `business_app`, `history_import`), flags `historical/replay`, timestamp original e id do provider. Eles não podem passar cegamente por `IncomingMessageProcessor`, pois disparariam menu, cobrança ou automações para mensagens antigas/ecoadas.

## 11. Modelagem de dados prevista

### Escolha recomendada: C — híbrida

Manter `whatsapp_instances` como raiz do canal e criar uma configuração Meta 1:1 específica, por exemplo `meta_whatsapp_connections`. Não ampliar indefinidamente o JSON principal e não criar uma tabela genérica cheia de colunas exclusivas da Meta.

`whatsapp_instances` deve manter:

- `organization_id`;
- `provider`;
- nome/chave interna;
- telefone exibido;
- estado canônico;
- ativo;
- timestamps operacionais genéricos.

`meta_whatsapp_connections` deve conter conceitualmente:

- `organization_id` e `whatsapp_instance_id` com FK/unique;
- `connection_mode` (`cloud_api`, `coexistence`);
- `meta_business_id`;
- `meta_waba_id`;
- `meta_phone_number_id` com unique global;
- `display_phone_number`;
- `verified_name`;
- `quality_rating`;
- `access_token` encrypted;
- `token_expires_at`;
- `webhook_subscribed_at`;
- `connected_at`;
- `last_health_check_at`;
- `status`, `last_error_code`, `last_error_at`;
- metadata sanitizada para informações provider-specific de baixo risco.

### Equivalências atuais

| Necessidade | Atual |
|---|---|
| provider | `whatsapp_instances.provider` |
| connection mode | `settings.cloud_api_connection_mode=embedded_signup` (semântica inadequada) |
| Business ID | somente configuração global `MetaEmbeddedSignupSetting.business_id`; não há business do tenant claramente persistido |
| WABA ID | `settings.cloud_api_business_account_id` |
| Phone Number ID | `settings.cloud_api_phone_number_id` |
| display phone | `whatsapp_instances.phone_number` |
| verified name | `settings.cloud_api_verified_name` |
| quality rating | `settings.cloud_api_quality_rating` |
| access token | `settings.cloud_api_access_token` com `enc::` |
| expiry | `settings.cloud_api_token_expires_at` |
| webhook subscribed | implícito no connect; timestamp específico ausente |
| connected | `last_connected_at` e `settings.cloud_api_connected_at` |
| health check | `settings.cloud_api_last_test_at/status/message` |
| status | `whatsapp_instances.status` |

App Secret e Verify Token pertencem à configuração global da aplicação, não à conexão de cada tenant. PIN técnico só deve existir se o fluxo realmente exigir e com escopo/rotação documentados.

## 12. Estratégia de testes

### Cobertura existente relevante

- `MessagingCoreTest`: registry, aliases, DTO/adapters.
- `CloudApiWebhookTest`: verificação, inbound, idempotência, interactive e status.
- `MetaEmbeddedSignupTest`: configuração global, criptografia, signup, nonce, idempotência e edição segura.
- `EvolutionGoWebhookTest`: 48 cenários de inbound, mídia, routing, auth, status e native Go.
- `WhatsappOnboardingReliabilityTest`: 21 cenários de QR/pairing/retry/status/cross-tenant.
- `WhatsappInstanceSettingsTest`: permissões, settings e testes reais simulados dos providers.
- `EventEngineTest`: persistência, envio e delivery.
- `TenantContextTest`: anti-IDOR e jobs/eventos tenant-aware.
- `ErproSaasLicensingTest`: snapshot, denial, grace, webhook assinado e refresh.
- `HealthEndpointTest`: liveness/readiness e 503 seguro.
- `FeliMeetIntegrationTest`: boundary separada e webhook idempotente.

Execução focada nesta auditoria:

```text
Lote 1: 66 testes, 279 assertions — aprovado
Lote 2: 101 testes, 409 assertions — aprovado
Total: 167 testes, 688 assertions — 0 falhas
PHP: 8.3.30 por caminho absoluto
```

### Novos testes obrigatórios

1. assinatura Meta ausente/inválida sempre rejeitada em produção;
2. payload com múltiplos entries/changes/messages/statuses processa todos uma vez;
3. corrida de duplicidade retorna sucesso idempotente, não 500;
4. Phone Number ID único cross-tenant no banco;
5. webhook de tenant A nunca resolve conexão do tenant B;
6. entitlement ausente/suspenso antes do inbound, enqueue, worker e retry;
7. licença muda entre enqueue e execução;
8. timeout outbound não reenvia sem reconciliação/idempotency support;
9. crash após provider aceitar e antes de persistir resposta;
10. mídia por provider via registry;
11. `markAsRead` apenas em provider que declare capability;
12. Meta `messages`, `statuses`, `smb_message_echoes`, `history`, `smb_app_state_sync` com fixtures reais sanitizadas;
13. history não dispara auto reply/menu/pagamento/automação;
14. echo associa mensagem existente sem criar outbound duplicada;
15. token rotation/expiry/attention_required;
16. filas sem worker, poison event, replay e backlog;
17. contract tests em staging Meta/Evolution, além de `Http::fake`.

## 13. FeliMeet

FeliMeet não é apenas uma possibilidade futura: já há `MeetingProvider`, `FeliMeetApiAdapter`, `MeetingManager`, `MeetingController`, `FeliMeetWebhookController`, modelo `Meeting`, rotas dentro da conversa e eventos `meeting.created`, `meeting.started`, `meeting.ended` etc.

A boundary é separada de WhatsApp e deve permanecer assim. O convite usa `OutboundMessageSender`, o que é correto conceitualmente, embora hoje seja síncrono dentro do request. Eventos `call.started`, `call.answered`, `call.ended` podem ser adicionados no catálogo/timeline ou mapeados a `meeting.*`, sem entrar no contrato de provider WhatsApp. Nenhuma alteração FeliMeet é recomendada nesta fase.

## 14. Plano incremental

### FASE 0 — Production Hardening

**Objetivo:** eliminar riscos de segurança, entitlement e operação antes de ampliar a Meta.

**Pode ser implementado agora**

- fail-closed da assinatura Meta;
- processamento completo de batches Meta atuais;
- gate de entitlement consistente no ingresso e antes de efeito externo;
- tenant context no retry;
- política única para delivery incerto;
- alinhamento de filas/configuração e observabilidade;
- correção idempotente da corrida de webhook.

**Arquivos/componentes:** `WhatsAppCloudApiWebhookController`, `EvolutionGoWebhookController`, `MessageService`, `OutboundMessageSender`, `OutboundMessageRetryService`, `RetryWhatsappOutboundMessage`, `ProcessDomainEvent`, `ReadinessProbe`, configs de queue/health, Supervisor e documentação operacional.

**Migrations:** receipt de webhook/provider event se necessário; constraint/index para identificadores só deve ser feita após auditoria de dados. Não criar nesta execução.

**Testes:** segurança, concorrência/idempotência, entitlement em todos os estágios, worker/replay, staging real.

**Riscos:** bloquear webhook por segredo mal configurado; mudança na política de retry; backlog ao habilitar workers obrigatórios.

**Critérios de conclusão:** nenhum webhook Meta sem assinatura; nenhuma persistência/saída indevida após revogação; zero retry automático de outcome incerto; readiness 200 no staging com DB/cache/storage/RabbitMQ/scheduler/workers; replay testado.

### FASE 1 — Provider Architecture

**Objetivo:** fazer todo envio/download/normalização atravessar registries/ports existentes sem mudar comportamento Evolution.

**Arquivos/componentes:** `MessagingProvider*`, adapters, DTOs, `ConversationMessageController`, `ConversationController`, `ConversationAttachmentService`, AutoReply, DepartmentSelection, InternalServiceFlow, TransferNotification, Payments, SalesMenu, Events e Ticket.

**Migrations:** nenhuma obrigatória.

**Testes:** contract suite executada contra adapters Evolution e Meta; snapshots de payload/resultado; regressão integral Evolution.

**Riscos:** diferenças de erro/retry e mídia ocultas nos services legados.

**Critérios de conclusão:** busca estática não encontra bifurcação Meta/Evolution no domínio; somente adapters/webhooks/onboarding conhecem classes específicas; um fake provider passa a contract suite sem alterar domínio.

### FASE 2 — Meta Connection / Embedded Signup

**Objetivo:** consolidar a conexão oficial Tech Provider e persistir estado queryable/seguro.

**Arquivos/componentes:** `MetaEmbeddedSignupService`, controller Meta, settings global, onboarding existente, views e `WhatsappInstance`/novo modelo de conexão.

**Migrations:** tabela `meta_whatsapp_connections` (ou nome alinhado), unique Phone Number ID, índices org/WABA/status; backfill transacional do JSON; manter leitura compatível durante rollout.

**Testes:** OAuth state, WABA/phone ownership, idempotência, cross-tenant, criptografia, expiry, reconnect, disconnect, rollback/backfill.

**Riscos:** dados existentes no JSON, duplicidades prévias, rotação de token/App Secret e compatibilidade do cadastro manual.

**Critérios de conclusão:** Embedded Signup retomável; IDs consultáveis/indexados; nenhum App Secret por tenant; status diagnóstico canônico; Evolution inalterado.

### FASE 3 — Meta Messaging

**Objetivo:** produção oficial de texto, imagem, documento, áudio, vídeo, receipt e leitura pela arquitetura canônica.

**Arquivos/componentes:** adapter Meta, normalizer, outbound provider, webhook controller fino, media provider, status handler e capabilities.

**Migrations:** provider event receipts/checkpoints e, se necessário, campos canônicos de provider status/error; apenas aditivas.

**Testes:** batches, mídia, statuses, mark-read, rate limit, token expiry, 429/5xx, outcome incerto, contract/staging.

**Riscos:** limites Meta, janela/template, formatos de mídia, ordem de status e webhooks fora de ordem.

**Critérios de conclusão:** paridade mínima com Evolution para núcleo de atendimento; zero condicionais novas no domínio; contract tests e testes reais de staging aprovados; métricas e alertas ativos.

### FASE 4 — Meta Coexistence

**Objetivo:** suportar `connection_mode=coexistence` com echo, history e app state sem efeitos duplicados.

**Arquivos/componentes:** normalizer Meta, DTOs/event handlers de echo/history/sync, jobs de importação, checkpoints e UI de status.

**Migrations:** connection mode; receipts/checkpoints de history/app sync; origem/historical flag se o modelo canônico precisar.

**Testes:** fixtures de todos os eventos, paginação/checkpoint, replay, ordem, dedup, history sem automação, echo sem resend.

**Riscos:** volume histórico, eventos fora de ordem, duplicidade entre app e Cloud API, semântica de leitura/status.

**Critérios de conclusão:** reconciliação repetível e idempotente; retomada após falha; nenhum menu/auto reply disparado por history/echo; diagnóstico de sync visível.

### FASE 5 — Production Hardening Meta

**Objetivo:** comprovar operação Meta sob carga e falha.

**Arquivos/componentes:** métricas, logs sanitizados, alertas, dashboards/runbooks, health de conexão e jobs de manutenção.

**Migrations:** somente retenção/observabilidade se comprovadamente necessárias.

**Testes:** soak/load, 429, timeout, indisponibilidade Graph, token revogado, webhook burst, worker restart, backup/restore e rollback.

**Riscos:** quotas/custos, crescimento de payload/receipts, rotação de credencial e dependência externa.

**Critérios de conclusão:** SLOs definidos e medidos; alertas acionáveis; runbook de token/webhook/replay; restore e rollback exercitados; aceite de homologação real.

### FASE 6 — FeliMeet

**Objetivo:** evoluir a integração já existente sem misturar domínios.

**Arquivos/componentes:** boundary `Contracts/Meetings`, adapter/API FeliMeet, manager/controller/webhook, UI da conversa e timeline.

**Migrations:** somente referências/estado de reunião necessárias; nunca infraestrutura LiveKit.

**Testes:** entitlement, idempotência, HMAC/replay, cross-tenant, create/invite/start/end/failure.

**Riscos:** duplicidade de convite, estado remoto divergente e disponibilidade do FeliMeet.

**Critérios de conclusão:** API FeliMeet é a única integração; eventos/timeline coerentes; botão protegido por entitlement; WhatsApp apenas envia o convite via provider canônico.

## 15. Classificação final

### Pode ser implementado agora

- Fase 0 completa.
- Testes e observabilidade sem alteração de contrato externo.
- Convergência incremental para o registry existente, protegida por testes.
- Desenho/backfill dry-run da futura tabela Meta.

### Deve ser corrigido antes

- assinatura Meta fail-open;
- entitlement tardio/inconsistente;
- retry de resultado incerto;
- batches Meta truncados;
- idempotência concorrente;
- workers/readiness/RabbitMQ e PHP 8.3 no ambiente alvo;
- lookup/unicidade de Phone Number ID.

### Pode esperar

- templates/interativos/reactions/profile além do núcleo;
- Coexistência completa até messaging Cloud API comum estar estável;
- renomeação ampla de `WhatsappInstance` para `Channel`;
- limpeza de todos os nomes legados;
- mudanças FeliMeet além da boundary já existente;
- CRM/oportunidades.

## Arquivos principais por fase

| Fase | Arquivos/classes principais |
|---|---|
| 0 | `WhatsAppCloudApiWebhookController`, `MessageService`, `OutboundMessageSender`, `OutboundMessageRetryService`, `RetryWhatsappOutboundMessage`, `ProcessDomainEvent`, `ReadinessProbe`, `config/queue.php`, `config/health.php`, `deployment/supervisor/*` |
| 1 | `MessagingProvider`, `MessagingProviderRegistry`, DTOs, adapters e todos os services/controllers listados no acoplamento alto |
| 2 | `MetaEmbeddedSignupSetting`, `MetaEmbeddedSignupService`, `MetaWhatsAppOnboardingController`, `WhatsappInstanceController`, `OnboardingManager`, views Meta/onboarding, novo modelo Meta |
| 3 | `MetaCloudApiAdapter`, `WhatsAppCloudApiService`, webhook Meta, media/status/read capabilities |
| 4 | normalizer Meta, novos DTOs de echo/history/sync, jobs/checkpoints e UI de diagnóstico |
| 5 | health/métricas/logs/runbooks/deployment e contract/load tests |
| 6 | `MeetingProvider`, `FeliMeetApiAdapter`, `MeetingManager`, controllers/webhook, timeline e UI da conversa |

## Alterações realizadas nesta auditoria

- Código de produção: nenhuma.
- Schema/migrations: nenhuma.
- Endpoints: nenhum.
- Configuração: nenhuma.
- AGENTS.md: não alterado; ele contém regras de trabalho, não é registro oficial de estado/continuidade.
- Arquivo criado: somente este relatório.

