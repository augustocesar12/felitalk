# FeliTalk — Mapa de modernização

> Fase 1.5: boundary genérico protegido por teste; compatibilidade escolar em `app/Legacy/School`; identidades, referências externas, contexto/tópico, assignment/SLA/auditoria, oportunidades e regras implementados. Inventário em `felitalk-school-legacy-map.md`.

**Legenda de decisão:** `KEEP`, `REFACTOR`, `REPLACE`, `REMOVE`, `NEW`.  
**Legenda de origem:** FeliTalk, escolar/ETEC, Laravel base, integração específica.

| Módulo | Estado atual | Origem | Decisão | Prioridade | Direção |
| --- | --- | --- | --- | --- | --- |
| Bootstrap Laravel | moderno | Laravel/FeliTalk | KEEP | média | manter Laravel 13/PHP 8.3 e padronizar ambiente |
| Autenticação | completo | Laravel + legado | REFACTOR | alta | policies, sessões e linguagem FeliTalk |
| Organizações/tenants | funcional | legado evoluído | REFACTOR | crítica | TenantContext, scopes/repositories e testes anti-leak |
| Domínios por organização | moderno | FeliTalk | KEEP | alta | preservar validação e administração |
| Usuários | funcional | legado | REFACTOR | alta | separar Agent e identidade de usuário quando necessário |
| Roles | funcional-limitado | legado | REPLACE | alta | catálogo RBAC granular e compatibilidade temporária |
| Departamentos | completo-acoplado | escolar | REFACTOR | alta | manter estrutura, retirar settings não pertencentes |
| Equipes/filas | implícito | escolar | NEW | alta | Queue/Team/AssignmentPolicy explícitos |
| Horários | funcional | legado útil | KEEP | média | reutilizar por tenant/departamento/agente |
| SLA | parcial | legado | REFACTOR | alta | timers, violações, eventos e métricas |
| Contatos | parcial | escolar | REPLACE | crítica | Contact + ContactIdentity + campos customizados |
| Students/Classrooms | completo-específico | escolar | REMOVE/EXTRACT | baixa | mover para add-on/vertical após decisão comercial |
| Conversas | completo-acoplado | escolar | REPLACE | crítica | novo application service e compatibilidade com tabela atual |
| Status de conversa | inconsistente | escolar/ticket | REPLACE | crítica | state machine canônica + mapeamento legado |
| Contexto/tópico | JSON/parcial | legado | NEW | alta | ConversationContext e ConversationTopic |
| Mensagens | completo | legado evoluído | REFACTOR | crítica | DTOs, types canônicos e provider-neutral domain |
| Idempotência inbound | funcional | FeliTalk | KEEP | crítica | formalizar chave `(provider, provider_message_id)` |
| Evolution Go | completo | integração | REFACTOR | crítica | adapter de MessagingProvider |
| Meta Cloud API | completo | integração | REFACTOR | crítica | adapter de MessagingProvider |
| Anexos/mídia | completo | legado evoluído | REFACTOR | alta | media service, tenancy, malware/size policy e jobs |
| Templates | completo | legado útil | KEEP/REFACTOR | média | adaptar a canais e variáveis canônicas |
| Respostas rápidas | funcional | legado útil | KEEP | média | revisar escopo/UX |
| Timeline | parcial | legado útil | REFACTOR | alta | unificar projeção de eventos de negócio |
| Event bus/outbox | parcial-moderno | FeliTalk | KEEP/REFACTOR | crítica | contratos, versionamento, retries e DLQ |
| Broadcast realtime | parcial | FeliTalk | REFACTOR | alta | corrigir build e cobrir autorização/reconnect |
| Webhooks de automação | moderno-parcial | FeliTalk | KEEP/REFACTOR | alta | catálogo, replay protection e retenção |
| n8n | genérico | integração | KEEP/REFACTOR | alta | consumir eventos versionados; nunca ser state store |
| Motor de regras | ausente | FeliTalk | NEW | alta | DSL segura de trigger/conditions/actions |
| Auto replies/keyword routing | funcional-hardcoded | legado | REPLACE | alta | strategies/actions do rule engine |
| Notificações | funcional | legado útil | KEEP/REFACTOR | média | eventos e preferências por usuário |
| CRM Opportunity | experimental | escolar | REPLACE | alta | Opportunity canônica, status e lifecycle |
| Pipeline/Stage | ausente | FeliTalk | NEW | alta | configurável por tenant |
| Venda de eventos/mesas | funcional-específico | vertical escolar | EXTRACT/REPLACE | baixa | bounded context/add-on; não moldar core |
| Payment records | funcional | legado evoluído | REFACTOR | alta | Payment, Transaction e GatewayAccount |
| PagBank | funcional | integração | REFACTOR | alta | PaymentGateway adapter |
| Asaas | funcional | integração | REFACTOR | alta | PaymentGateway adapter |
| AbacatePay | funcional | integração | REFACTOR | alta | PaymentGateway adapter |
| IA/resumo | experimental | FeliTalk | REFACTOR | média | AIService/AIProvider e políticas |
| OCR/transcrição | funcional-experimental | FeliTalk | KEEP/REFACTOR | média | jobs, consentimento, custo e retenção |
| Copiloto | ausente | FeliTalk | NEW | média | painel humano-no-loop |
| Knowledge base | ausente | FeliTalk | NEW | baixa | isolamento tenant e ingestion pipeline |
| Video/LiveKit/TURN | ausente | FeliTalk | NEW | alta | domínio e backend token service |
| Integrações incorporadas | moderno-parcial | FeliTalk | KEEP/REFACTOR | média | escopos, commands e audit |
| Feature gating | funcional-parcial | ERPRO/FeliTalk | REFACTOR | alta | FeatureManager independente de nomes de plano |
| Auditoria | plataforma apenas | FeliTalk | REFACTOR | alta | trilha de domínio com actor/before/after/source |
| Privacidade | parcial | FeliTalk | KEEP/REFACTOR | alta | policy, scheduler e data inventory |
| Relatórios | funcional-pesado | legado | REPLACE progressivo | média | read models/queries paginadas/export jobs |
| Tickets internos | funcional | escolar | EXTRACT | baixa | módulo opcional com entidade própria |
| Inventário | funcional | escolar | REMOVE/EXTRACT | baixa | não pertence ao core conversacional |
| UI atendimento | funcional-legado | escolar | REPLACE progressivo | alta | workspace 3 colunas e componentes menores |
| Design system | parcial | ERPRO | REFACTOR | média | tokens/componentes FeliTalk independentes |
| Documentação README | obsoleta | escolar | REPLACE | alta | onboarding e visão FeliTalk |
| Test infrastructure | ampla-quebrada | FeliTalk | REFACTOR | crítica | corrigir Vite manifest e separar testes de infra |
| Deploy/observabilidade | parcial | FeliTalk | REFACTOR | alta | worker topology, health, logs e métricas |

## Sequência Strangler recomendada

```text
Controllers/webhooks existentes
        ↓
Application facade canônica
        ↓
Ports: MessagingProvider / TenantContext / EventPublisher
        ↓
Adapters Meta, Evolution e LegacyConversation
        ↓
Migração consumidor a consumidor
        ↓
Desativação do dual path e serviços legados
```

## Critérios para KEEP

Um componente somente permanece sem adapter se representar o domínio atual, respeitar tenant, ser testável, não depender de provider e possuir limites claros. `DomainEventBus`, estruturas de webhook, controle de integrações e parte do schema central são os candidatos mais fortes.

## Condições para remoção

Nenhuma tabela ou módulo escolar deve ser removido nesta fase. Antes de remoção: medir uso e volume, identificar integrações, criar export/backfill, executar dual read quando necessário, obter aceite funcional e manter rollback documentado.
