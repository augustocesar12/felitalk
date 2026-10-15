# Message Governor G0.2-A — controle operacional por escopo

Implementação local; **não é autorização para ativar em produção**. As verificações comerciais continuam pertencendo ao ERPRO. Este controle só governa as três políticas já existentes e não substitui autorização, entitlement, consentimento ou validação do provider.

## Persistência e precedência

- Global: chave `message_governor.global` em `platform_settings.value`.
- Tenant: chave `message_governor` em `organizations.settings`.
- Instância: mesma chave em `whatsapp_instances.settings`, sempre consultada com `organization_id`.
- Em cada configuração: `mode` (`off`, `shadow`, `enforce`) e, opcionalmente, `policies` com `human_precedence`, `duplicate_suppression` e `cooldown`.

O modo de cada política é o **mínimo** na ordem `off < shadow < enforce` entre teto legado, global, política global, tenant, política tenant, instância, política instância e subflag legada aplicável. Assim, qualquer `off` explícito prevalece, mesmo em escopo mais amplo. Global e tenant ausentes são `off`; política tenant ausente é `off`; instância e política da instância ausentes herdam o tenant. Valor inválido é `off`. Erro de leitura ou identidade tenant/instância inválida resolve tudo como `off`.

`MESSAGE_GOVERNOR_ENABLED=true` estabelece teto `enforce`; se falso, `MESSAGE_GOVERNOR_SHADOW_ENABLED=true` estabelece teto `shadow`; ambos falsos estabelecem `off`. Essas flags **não ativam tenants sozinhas**. `MESSAGE_HUMAN_PRECEDENCE_ENABLED` e `MESSAGE_COOLDOWN_ENABLED` continuam tetos individuais: quando falsas, as respectivas políticas são `off`. Alterar env/config cache exige o procedimento normal de release/restart; para kill switch operacional, use as configurações persistidas abaixo.

O `GovernorScopeResolver` consulta o banco novamente a cada avaliação, sem cache compartilhado ou local. O mesmo objeto de dispatch em um worker longo lê a configuração atualizada na próxima decisão após o commit. O desligamento **não interrompe uma decisão já iniciada**; não há limite máximo de segundos garantido para todos os processos, pois uma avaliação ou envio em andamento pode concluir. Para envios novos após commit e leitura do banco primário, a mudança vale na próxima resolução. Sem conectividade com o banco de configuração, a resolução desliga as novas políticas, mas outras etapas do envio ainda podem falhar conforme suas próprias regras. Não usar réplica com lag para essa leitura sem nova análise.

## Comando interno

`governor:mode` é exclusivo de operador com acesso ao shell, exige ID de usuário ativo com `is_platform_admin`, motivo e registra `platform_audit_logs` na mesma transação. O ID de `--actor` é informado pelo operador do shell; a CLI não autentica a identidade humana do shell. A trilha deve ser correlacionada com o acesso operacional ao servidor. Não conceder shell aos administradores comuns do tenant.

Exemplos de sintaxe, **não executar em ambiente real sem plano de rollout**:

```text
php artisan governor:mode global enforce --actor=1 --reason="janela aprovada"
php artisan governor:mode tenant shadow --organization=42 --actor=1 --reason="canario aprovado"
php artisan governor:mode instance off --organization=42 --instance=7 --actor=1 --reason="kill switch"
php artisan governor:mode policy off --policy=duplicate_suppression --actor=1 --reason="kill switch global da politica"
php artisan governor:mode policy enforce --organization=42 --policy=duplicate_suppression --actor=1 --reason="politica tenant"
php artisan governor:mode policy shadow --organization=42 --instance=7 --policy=duplicate_suppression --actor=1 --reason="politica instancia"
```

Uma política requer que o modo do seu contêiner global, tenant ou instância já esteja configurado. Para ativar de fato, todos os tetos aplicáveis precisam permitir o modo desejado. Configuração de uma política global não autoriza tenants sem configuração explícita. Para emergência, `global off` desliga todas as políticas novas; `tenant off`, `instance off` ou `policy off` restringem o alvo. O comando não cancela mensagens legítimas persistidas nem altera `delivery_uncertain`.

Cada mensagem avaliada guarda em `payload.governor_resolution` IDs, modos efetivos, origens e timestamps relevantes, sem conteúdo/credenciais. `governor_disabled` indica ausência de política habilitada, `shadow_would_suppress` indica avaliação simulada com envio permitido, e o motivo específico indica supressão efetiva. Logs de shadow e supressão não incluem conteúdo.

## Validação e limites

Os testes de integração cobrem tenants isolados, instâncias, políticas, eventos duráveis, dispatch real com provider fake, shadow, enforce, kill switches, transições no mesmo serviço de dispatch, flags legadas, configuração inválida/indisponível e validação do provider com Governor `off`. SQLite cobre esses contratos de resolução/persistência; não há migration nova. Concorrência MySQL de envios equivalentes, fail-open, high/critical e menus repetidos permanecem nas próximas subfases, sem alteração semântica aqui. Antes de go-live: concluir G0.2-B/C/D/E, validar MySQL descartável quando houver semântica de concorrência/persistência adicional, executar smokes Meta/Evolution com números de teste e critérios GO/NO-GO do roteiro de rollout.
