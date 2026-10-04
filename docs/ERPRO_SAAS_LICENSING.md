# Licenciamento SaaS do FeliTalk

## Fonte de autoridade

O ERPRO decide comercialmente se uma organização pode usar o FeliTalk e quais capacidades e limites foram contratados. O FeliTalk mantém somente uma projeção local para decisão rápida e para tolerar indisponibilidade curta.

Cada organização recebe `licensing_external_id` UUID estável e `licensing_status` (`pending_activation`, `licensed`, `suspended`, `revoked` ou `legacy_local`). O vínculo SaaS usa esse UUID; não usa domínio e não cria instalação ERPRO por organização.

## Precedência

Quando existe `organization_licenses`, o snapshot ERPRO é obrigatório. `feature_entitlements` local pode desligar operacionalmente um recurso contratado, mas nunca conceder um recurso negado ou ausente no ERPRO. Organizações antigas sem vínculo continuam temporariamente em `legacy_local` para compatibilidade.

O provider Meta usa a chave interna `whatsapp_meta`. O ERPRO pode enviar o slug comercial `whatsapp-meta`; o tradutor de licença aceita essa chave mesmo se o cache de configuração do deploy ainda não tiver carregado o mapeamento de `config/event_engine.php`. Quando ambas as chaves vierem no snapshot, a chave interna explícita prevalece, inclusive para negação.

## Snapshot e resiliência

`organization_licenses` distingue:

- `last_check_attempt_at`: última tentativa, com ou sem sucesso;
- `last_validated_at`: última autorização válida recebida;
- `last_failed_at`: última falha de comunicação;
- `valid_until`: prazo local máximo do último grant;
- `last_error`: motivo de negação ou falha sanitizada.

Uma falha de comunicação preserva o último grant somente até `valid_until` (24 horas por padrão, limitada pela expiração/carência informada pelo ERPRO). Uma negação explícita substitui imediatamente o snapshot, zera entitlements/limites e atualiza o estado comercial; não há grace local contra suspensão ou revogação.

Requests comuns usam snapshot válido. Quando ele está desatualizado mas ainda autorizado, apenas um job de refresh é enfileirado por licença. Um cache lock impede refresh remoto concorrente. `erpro:sync`, executado a cada 15 minutos, é o fallback periódico.

### Contrato comercial v2

Respostas com `schema_version >= 2` preservam `commercial_contract` integralmente no snapshot. Entitlements canônicos e limites efetivos têm precedência sobre os campos legados. Para cada quota, o FeliTalk usa exclusivamente `effective`; `base` e `addon` não são recalculados localmente. `unlimited=true` mantém `effective=null`, sem valores mágicos ou cálculo percentual. Storage permanece em bytes no domínio e só é formatado na interface.

Se um limite específico não existir no contrato v2, a leitura usa os aliases conhecidos do `limits` legado. Snapshots sem `schema_version` continuam sendo interpretados como v1. A Área do Cliente combina essa projeção comercial com o uso local, sem chamar o ERPRO durante o render.

Sincronização administrativa de uma organização:

```bash
php artisan erpro:sync --organization=ORGANIZATION_ID
```

Sincronização de todas as organizações:

```bash
php artisan erpro:sync
```

O sucesso pode ser verificado em `organization_licenses.last_validated_at`, `snapshot.schema_version`, `snapshot.commercial_contract` e no log `erpro_license_sync_completed`. Esses comandos devem ser executados somente no ambiente pretendido e não fazem parte do deploy desta fase.

## Propagação imediata

`POST /webhooks/erpro/licensing` exige event ID, timestamp recente e HMAC-SHA256 sobre `timestamp.body`. Eventos são persistidos por UUID para idempotência, limitados ao produto FeliTalk e localizados pelo UUID externo do tenant. Um evento válido enfileira a revalidação; ele não concede acesso diretamente.

Configuração necessária: a URL única por ambiente está descrita em `docs/FELITALK_SAAS_ACTIVATION.md`.

```text
ERPRO_APP_SLUG=felitalk
ERPRO_LICENSING_WEBHOOK_SECRET=...
```

`client_id` e `client_secret` são lidos preferencialmente de `PlatformRegistration`. As variáveis S2S legadas permanecem apenas como fallback compatível.

O vínculo local é criado automaticamente pelo provisioning. `php artisan erpro:bind-saas {organization}` permanece disponível somente para recuperação administrativa e compatibilidade.

## Billing local e transição

Nenhuma tabela foi removida. A classificação atual é:

| Estrutura | Classificação | Tratamento nesta fase |
|---|---|---|
| `billing_plans` | duplicação comercial/compatibilidade | preservada, sem conceder features a organizações sob ERPRO |
| `organization_subscriptions` | histórico e compatibilidade | preservada; cobrança local não altera plano/licença ERPRO |
| `subscription_invoices` | histórico financeiro | preservada |
| `platform_billing_settings` | operação legada | preservada para contratos ainda não migrados |
| `feature_entitlements` em settings | configuração operacional/legado | pode negar localmente; não pode conceder contra ERPRO |
| `organization_licenses` | projeção operacional necessária | evoluída para o contrato SaaS e rastreabilidade |

`billing:renew` remove concessões locais ao suspender uma assinatura legada. Em organizações vinculadas ao ERPRO, `PlatformBillingService` não aplica plano pago local. A remoção futura das tabelas depende de migração de histórico e confirmação de que não restam organizações `legacy_local`.

## Cadastro público

O cadastro cria UUID de licenciamento e estado `pending_activation`. `is_active` continua representando a existência operacional do registro, não autorização comercial. Os middlewares de tenant e integração exigem autorização comercial antes do acesso protegido. A associação ERPRO e a validação deverão preceder o onboarding, que não foi implementado nesta fase.
