# Validação MySQL — 14/09/2026

## Resultado

- Engine: MySQL 8.4.3 local do Laragon.
- Banco existente `etec_pro`: 56 migrations aplicadas e 5 pendentes.
- Validação limpa: todas as 60 migrations, incluindo a preparação Production V1, executaram com sucesso em banco temporário isolado.
- Schema resultante: 78 tabelas, 517 entradas de índice e 179 foreign keys.
- O banco temporário foi removido após a coleta; o banco `etec_pro` não recebeu migrations.

## Migrations pendentes no banco existente

```text
2026_09_08_120000_create_meta_embedded_signup_settings
2026_09_08_160000_expand_automation_webhook_secret_column
2026_09_09_123000_add_soft_deletes_to_conversations_table
2026_09_13_000001_add_platform_phone_to_meta_embedded_signup_settings
2026_09_14_000001_prepare_production_v1_domains
```

## Volumes observados

O conjunto é pequeno e não representa carga empresarial:

| Tabela | Registros aproximados |
| --- | ---: |
| conversation_events | 61 |
| conversation_messages | 37 |
| department_business_hours | 28 |
| user_business_hours | 14 |
| message_templates | 7 |
| departments | 5 |
| conversations | 4 |
| contacts | 3 |
| users | 3 |
| whatsapp_instances | 2 |

`information_schema.table_rows` é estimativa do InnoDB. Testes de performance precisam de massa controlada em staging.

## Índices críticos confirmados

- mensagens: `(organization_id, whatsapp_instance_id, external_message_id)` unique;
- mensagens: `(conversation_id, created_at)`;
- conversas: tenant + status/data, departamento/status e responsável/status;
- contatos: `(organization_id, phone)` unique;
- eventos: `event_id` e `deduplication_key` unique, além de `(status, id)`;
- oportunidades novas: tenant/pipeline/stage/status, tenant/owner/status e tenant/contact/data;
- rules: tenant/trigger/enabled/priority;
- vídeo: public id unique, identidade de sala por tenant/provider e consulta por conversa/status.

## Gate antes de aplicar no banco existente

1. gerar backup verificável do banco e storage;
2. medir duração/locks das migrations pendentes em cópia de staging;
3. validar aplicação compatível antes e depois da migration;
4. aplicar em janela documentada;
5. executar health/readiness e smoke tests;
6. manter rollback de release; schema aditivo não deve ser revertido automaticamente com perda de dados.
