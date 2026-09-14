# FeliTalk — Arquitetura atual

## Visão geral

```text
Blade/Web + API + Webhooks
          │
          ├── Controllers extensos
          │       ├── Services WhatsApp/Payments/Events/AI
          │       └── Eloquent models tenant-aware manualmente
          │
          ├── DomainEventBus → domain_events → ProcessDomainEvent
          │                                      ├── IncomingMessageProcessor
          │                                      ├── OutboundMessageSender
          │                                      └── event_deliveries → webhooks/n8n
          │
          └── Reverb → canais por organização/conversa

Infra: MySQL | Queue sync/RabbitMQ | Cache file/Redis | Reverb | Storage local
Providers: Evolution Go | Meta | PagBank | Asaas | AbacatePay | OpenAI | Brevo
```

## Camadas reais

O código usa separação Laravel convencional, não camadas de domínio formais:

- **Presentation:** routes, middleware, controllers e Blade;
- **Application misturada:** controllers e services coordenam transações, autorização, domínio e provider;
- **Domain anêmico/híbrido:** models contêm relações, labels e helpers, enquanto regras vivem em services;
- **Infrastructure:** services concretos usam HTTP diretamente e são injetados/chamados no application flow.

Não há repositories, DTOs dedicados, ports/interfaces de provider ou bounded contexts explícitos.

## Fluxo inbound

```text
Evolution/Meta webhook
   → autenticar e localizar WhatsappInstance
   → parse específico do provider
   → verificar duplicidade
   → DB transaction
       → ContactService
       → ConversationService
       → MessageService
       → ConversationEvent
       → DomainEvent(message.received), se habilitado
   → ProcessDomainEvent ou chamada direta
   → IncomingMessageProcessor
       → internal service
       → department selection
       → event/table sales
       → sales menu
       → payment flow
       → keyword routing
       → notification / auto reply / attachment
```

A sequência é determinística, mas está codificada como cadeia de `if` e ordem de services.

## Fluxo outbound

```text
UI/API/automação
   → ConversationMessage pending
   → message.send_requested
   → OutboundMessageSender
   → claim pending → sending
   → if provider == Meta then WhatsAppCloudApiService else EvolutionGoService
   → persistir sent/failed/uncertain
   → DomainEvent message.sent/message.failed
```

## Modelo de dados central

```text
Organization
 ├── Users ←→ Departments
 ├── WhatsappInstances
 ├── Contacts ──< Conversations ──< ConversationMessages ──< Attachments
 │                    ├── ConversationEvents
 │                    ├── ConversationPayments
 │                    ├── CrmOpportunities
 │                    ├── EventCarts
 │                    └── InventoryMovements
 ├── DomainEvents ──< EventDeliveries >── AutomationWebhooks
 ├── IntegrationApplications ──< IntegrationIdentities
 └── Platform/licensing/billing/privacy entities
```

Quase todas as entidades empresariais possuem `organization_id`, mas relações e route bindings não o impõem automaticamente.

## Atendimento e autorização

O workspace principal é Blade server-rendered. `ConversationPermissionService` calcula ações de view/reply/assign/transfer/close/delete com base em role, vínculo a departamento, hierarquia e responsável. A fila é uma consulta sobre Conversation; não há agregado Queue.

## Eventos e automação

Existem dois sistemas complementares:

- `conversation_events`: histórico/timeline legível da conversa;
- `domain_events`: outbox durável para efeitos assíncronos e integrações.

O worker usa lock por organização/conversa para preservar ordem. Entregas externas usam HMAC e telemetria. Falhas anteriores podem impedir eventos seguintes da mesma conversa, exigindo operação de replay/resolução.

## Deployment observado

Há scripts para RabbitMQ/Reverb e refresh de runtime, além de workflow GitHub. O ambiente auditado usa MySQL, queue sync, cache file e Reverb. A topologia desejada e a real podem divergir; health checks devem validar worker de eventos, automações, broker, Reverb e scheduler separadamente.

## Limites atuais

- provider e domínio se referenciam diretamente;
- contexto comercial e de ticket usa JSON em Conversation;
- PaymentFlow coordena UI conversacional, provider, eventos e venda de mesas;
- regra determinística não é configuração, mas ordem de código;
- CRM e ensino são nomenclaturas rígidas;
- UI e JS estão concentrados em Blade grande;
- event engine é opcional, criando dois comportamentos operacionais;
- nenhuma arquitetura de vídeo existe.
