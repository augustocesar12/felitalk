# FeliTalk Production V1 — Readiness

> Fase 1.5 (14/09/2026): readiness cobre banco, cache, storage, fila/RabbitMQ, heartbeat do scheduler, event worker, automation worker e Reverb. Checks de infraestrutura são habilitados por ambiente. `/health/release` expõe somente release, SHA, build e ambiente.

**Atualizado em:** 14/09/2026  
**Regra:** `FEATURE COMPLETE` não implica `PRODUCTION READY`. Uma capability somente avança para produção após código, tenant isolation, autorização, erros, observabilidade, testes, performance e rollback.

| Capability | Status | Production ready? | Known risks | Blocking issues | Tests | Observability | Rollback | Owner |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| PHP/toolchain | HARDENING | Não | PHP default da máquina ainda é 8.2 | padronizar PHP 8.3 em CLI/CI | suíte executada em PHP 8.3.30 | logs de CI pendentes | reverter profile | Production Foundation |
| Vite/build | HARDENING | Não | requer validação no pipeline/staging | publicar e validar o mesmo artefato em staging | build e renders aprovados | build logs | reverter chamadas `@vite` | Production Foundation |
| Test suite | FEATURE COMPLETE | Não | depende de CI reproduzível e serviços reais | executar o mesmo gate em CI/staging | 393/393, 2.270 assertions | PHPUnit output | revert por slice | Production Foundation |
| MySQL real | HARDENING | Não | produção migrada; volumes de validação ainda pequenos | executar restore test e validar staging representativo | cadeia completa aprovada; produção com 0 pendentes | DB readiness ativo | dump pré-deploy preservado | Platform Operations |
| Tenant isolation | HARDENING | Não | consultas legadas ainda dependem de filtros explícitos | expandir TenantContext para toda entrada e job tenant-aware | 27 testes, 120 assertions, incluindo anti-IDOR | `tenant_id` no contexto de log HTTP | facade scoped compatível | Production Foundation |
| Messaging core | HARDENING | Não | compatibilidade ainda chama serviços legados internamente | eliminar dependências diretas remanescentes | ports/DTOs/registry/adapters cobertos | request/event context parcial | adapters encapsulam legado | Messaging |
| Meta Cloud API | HARDENING | Não | fail-open sem app secret e infraestrutura externa não validada | fail-closed e contract tests contra staging | adapter e webhooks aprovados | logs correlacionados no HTTP | adapter legado encapsulado | Messaging |
| Evolution Go | HARDENING | Não | contrato externo e mídia ainda dependem do serviço legado | contract/load tests contra staging | adapter e webhooks aprovados | logs correlacionados no HTTP | adapter legado encapsulado | Messaging |
| Event engine | HARDENING | Não | saída ainda possui caminho direto compatível; DLQ/replay operacional pendente | convergir saída e validar replay/broker | entrada e status usam evento durável; suíte focada aprovada | heartbeat e estado persistido | dispatcher síncrono compatível | Messaging/Automation |
| Queues | HARDENING | Não | workers/broker ainda não validados em staging | provisionar e monitorar RabbitMQ/workers | jobs parcialmente cobertos | `failed_jobs`; métricas do broker pendentes | profile anterior | Platform Operations |
| Health/readiness | HARDENING | Não | probes externos dependem da configuração do ambiente | validar queue/cache/storage reais em staging | 7 testes focados aprovados | endpoint e comando seguros | remover rotas/probe | Platform Operations |
| Logging/correlation | HARDENING | Não | correlação em jobs/eventos ainda não é fim a fim | propagar IDs para payloads e workers | headers e validação cobertos | request/correlation/tenant no contexto HTTP; JSON stderr disponível | middleware reversível | Platform Operations |
| Atendimento | FEATURE COMPLETE | Não | controller/UI monolíticos | fundação, state machine, SLA e load test | feature tests extensos | eventos/realtime parciais | fluxo legado | Atendimento |
| Realtime/Reverb | HARDENING | Não | build, reconnect e fallback | staging com múltiplas abas | testes parciais | sem métricas de conexão | polling existente | Atendimento/Platform |
| Workspace novo | IN PROGRESS | Não | UX escolar/Blade grande | implementar read models/use cases e painéis responsivos | contrato técnico documentado; UI pendente | métricas web pendentes | views/rotas atuais e feature flag planejada | UX/Design System |
| Automação/n8n | HARDENING | Não | contratos e recovery | versionamento, retries e replay | testes de event engine | delivery/alert parciais | webhooks atuais | Automation |
| Rule engine | IN PROGRESS | Não | schema preparado, sem evaluator | evaluator/action registry seguro | schema validado | `rule_executions` preparada | tabelas aditivas | Automation |
| Oportunidades | IN PROGRESS | Não | schema novo ainda sem backfill/UI | backfill/adapter/UI/RBAC | schema validado | atividades preparadas | `crm_opportunities` intacta | Opportunities |
| Pagamentos | HARDENING | Não | service monolítico | PaymentGateway e reconciliation | testes por provider existentes | logs parciais | services atuais | Payments |
| IA assistiva | HARDENING | Não | provider direto e policy dispersa | AI Gateway, budgets, fallback | testes parciais | usage log parcial | desabilitar feature | AI/Copilot |
| Video/LiveKit | IN PROGRESS | Não | infraestrutura externa não inventariada | endpoints/TLS/TURN/credentials e implementação do provider | contrato e schema validados | pendente | tabelas aditivas | Video |
| RBAC | HARDENING | Não | roles fixas e cobertura ainda não universal | permissions/policies críticas | anti-IDOR tenant aprovado | audit pendente | permission bridge | Production Foundation |
| Media/storage | HARDENING | Não | MIME/malware/retention | policy e jobs de mídia | attachment tests parciais | logs parciais | captura atual | Messaging/Platform |
| Backup/recovery | NOT STARTED | Não | RPO/RTO indefinidos | restore test em staging | pendente | backup alerts pendentes | procedimento pendente | Platform Operations |
| Deployment | HARDENING | Não | SSH manual e Supervisor legado com caminho fixo | reparar GitHub Actions e formalizar rollback automatizado | deploy SSH de 14/09 aprovado | health/readiness e smoke HTTP pós-deploy | release, build e dump anteriores preservados | Platform Operations |

## Bloqueadores P0 atuais

1. Isolamento tenant ainda não é uma fronteira obrigatória em todas as consultas, bindings e jobs legados.
2. O dump pré-deploy existe, mas restore, RPO e RTO ainda não foram exercitados em ambiente não produtivo.
3. DLQ/replay, lag e alertas de RabbitMQ ainda precisam de validação operacional contínua.
4. Reverb, LiveKit/TURN, providers WhatsApp e integrações externas ainda não passaram por testes de carga/falha em staging.
5. O envio de mensagens ainda mantém um caminho direto de compatibilidade e precisa convergir integralmente para o event engine.

## Evidência da última execução

```text
PHP:         8.3.30 na execução validada; CLI padrão da máquina ainda precisa ser padronizada
Build:       aprovado (Vite 8.2.2, public/build)
Testes:      393 executados; 393 aprovados; 0 falhos; 0 ignorados; 2.270 assertions; 74,15 s
MySQL real:  8.4.3; cadeia completa aprovada em banco temporário (78 tabelas, 517 índices, 179 FKs)
Banco local:  56 migrations aplicadas e 5 pendentes; maior tabela de negócio = 61 registros
Estilo:      arquivos desta fatia aprovados; verificação global conserva dívida antiga em 15 arquivos fora do escopo
```

## Último deploy de produção

```text
Data:        14/09/2026
Destino:     atendimento.erpro.cloud
Release:     .release-production-v1-20260914-1140
Migrations:  2 aplicadas; 0 pendentes após o deploy
Readiness:   HTTP 200 — database, cache, storage e queue aprovados
Smoke:       login, liveness, CSS e JavaScript HTTP 200
Backup DB:   .deploy-backups/felitalk-db-20260914-1140.sql.gz (dump validado)
Rollback:    release e build anteriores preservados
```

## Próximo gate

O gate `Baseline Verde` foi atingido no ambiente validado. O próximo gate, `Staging Operacional`, requer PHP 8.3 reproduzível em CI, backup/restore e aplicação segura das 5 migrations pendentes, além de smoke/load/failure tests de RabbitMQ, event engine, Reverb, providers WhatsApp, storage e LiveKit/TURN.
