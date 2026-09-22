# FeliTalk — Fase 0B: Production Hardening Operacional (22/09/2026)

## Escopo, baseline e resultado

Foram lidos integralmente `AGENTS.md`, `docs/MASTER_PLAN.md`, a auditoria Meta/multiprovider e o relatorio 0A de 22/09/2026. Inspecionados configs, jobs, rotas Artisan, scheduler, readiness, templates Supervisor, scripts e documentacao. Baseline antes das alteracoes: testes focados Health + EventEngine **24 testes/115 assertions, 0 falhas**; baseline 0A completo **544/2.844, 0 falhas**. Nenhuma migration, endpoint novo, mudanca de nome de fila, novo recurso Meta ou refatoracao multiprovider.

## Inventario final

A matriz detalhada `componente → conexao → fila → worker → obrigatoriedade → health` esta em `docs/operations/production-baseline.md`. Em resumo, `ProcessDomainEvent` usa `EVENT_ENGINE_CONNECTION/events`; `DeliverDomainEvent` usa `EVENT_ENGINE_CONNECTION/automations`; jobs sem `onQueue` (retry, OCR, IA, ERPRO/email) usam `QUEUE_CONNECTION/default`; `ProcessAsaasWebhook` usa `QUEUE_CONNECTION/payments`; transcricao usa `QUEUE_CONNECTION/OPENAI_TRANSCRIPTION_QUEUE` (padrao `transcriptions`). Realtime/Reverb sao opcionais no perfil AJAX. `messaging:dispatch`, expiração de carrinhos e heartbeats dependem de `schedule:run` a cada minuto.

Supervisor versionado consome as cinco filas base, com PHP 8.3 validado pelo wrapper `deployment/php83-exec.sh`; cron de exemplo versionado usa o mesmo wrapper. Os templates nao foram instalados nem alterados no servidor. `configure-rabbitmq-reverb.sh` agora valida PHP antes de mudar configuracao do broker. `FELITALK_PHP_BIN` permite caminho alternativo apos validacao no host. FPM e Composer devem ser validados separadamente no ambiente real.

## Divergencias e correcoes

| Achado | Acao |
| --- | --- |
| Realtime/Reverb usavam `/usr/bin/php`, possivelmente 8.2, enquanto as demais filas usavam caminho 8.3. | Todos os templates chamam o wrapper com verificacao de versao; cron de exemplo e script de configuracao tambem. Nenhum processo real foi reiniciado. |
| `ReadinessProbe` sondava somente `queue.default`, mas event engine pode publicar em conexao separada. | Check `event_queue` sonda `events` e rejeita divergencia da conexao consumida pelo Supervisor versionado. Perfil staging/producao exige RabbitMQ e heartbeat de scheduler, events, automations, background e payments. Transcricao exige heartbeat quando habilitada; Reverb/realtime continuam opcionais quando broadcast desabilitado. |
| `QUEUE_*` em `config/operations.php` nao controla varias filas; `event_engine.queue` e nominal, jobs usam nomes literais. | Roteamento preservado e divergencia documentada. Nenhum rename sem rollout atomico produtor/consumer. |
| Poison events tinham contagem, mas faltavam idade, conversa, IDs relacionados e alerta. | `messaging:status` ampliado; `messaging:inspect ID` read-only; `messaging:health` com limiares configuraveis e log seguro a cada cinco minutos. Ordering e `messaging:resolve` manual preservados. |
| Outcome unknown e mensagens antigas eram dificeis de localizar. | `messaging:uncertain` read-only lista tenant/conversa/provider/ID externo/idade/estado/razao segura; opcao `--include-failed`. Nao reenvia nem muda status. |
| Falhas de autenticacao Meta invalidas nao geravam sinal operacional consistente. | Logs estruturados sem assinatura, segredo ou payload para header ausente/malformado e HMAC invalido. |
| Documento antigo sugeria `php artisan`/Composer sem garantir PHP 8.3. | Baseline, manual RabbitMQ/Reverb, Supervisor e cron usam/explicam o wrapper e a validacao de FPM/Composer. |

## Readiness e observabilidade

CORE REQUIRED: DB, cache, storage, broker/queue, scheduler; events/automations se event engine ativo; background no perfil base. FEATURE REQUIRED: payments (requerido pelo baseline para nao deixar Asaas sem consumidor) e transcriptions quando habilitada. OPTIONAL: Reverb e realtime no perfil AJAX. Readiness retorna 503 se um requisito configurado falha; nao ha bypass para obter 200. `messaging:health` e alerta operacional separado: um poison event isolado nao derruba todos os tenants do balanceador. Os limiares sao configuraveis em `config/health.php` e `deployment/production-ajax.env.example`.

Logs/comandos cobrem: queue lag de inbound em `ProcessDomainEvent`, heartbeats de scheduler/workers, failed jobs, failed/blocked events, mensagens `sending`/`pending` antigas e `delivery_uncertain`, auth failure Meta, entitlement denied e falha de provider. Queue lag real e consumidores tambem exigem medicao no RabbitMQ. Nao foram adicionados secrets/payloads integrais aos diagnosticos.

## Poison, delivery uncertain e failed jobs

`failed_jobs`, `domain_events.status=failed`, `event_deliveries.status=failed`, `conversation_messages.status=failed` e `delivery_uncertain` significam falhas diferentes. `messaging:inspect` mostra vinculo com a mensagem quando ha `message_id` no evento, mas nao tenta desserializar/imprimir payload de failed_jobs. `queue:failed` auxilia a correlacao pelo job/ID. Nunca executar `queue:retry all` para envios. `messaging:resolve retry` exige exclusao/reconciliacao de efeitos parciais; `skip` libera ordering omitindo o efeito e exige registro de incidente. `message.send_requested` continua sem replay pelo comando. Playbook completo em `production-baseline.md`.

`messaging:uncertain` nao reenvia, nao altera `pending` e nao afirma que uma falha 4xx seja incerta. O operador consulta o provider pelo external ID/status; se nao provar nao entrega, mantem a incerteza e escala. Nenhum auto-skip ou retry cego foi introduzido.

## Arquivos, testes e migrations

Criados: `app/Services/Operations/MessagingOperationsReport.php`, `deployment/php83-exec.sh`, `deployment/felitalk-scheduler.cron.example`, `docs/operations/phase0b-staging-smoke.md`, `tests/Feature/MessagingOperationsTest.php` e este relatorio. Alterados: `app/Services/Operations/ReadinessProbe.php`, `config/health.php`, `routes/event-engine.php`, `app/Http/Controllers/WhatsAppCloudApiWebhookController.php`, `.env.example`, `deployment/production-ajax.env.example`, `deployment/configure-rabbitmq-reverb.sh`, os sete templates de `deployment/supervisor`, `docs/operations/production-baseline.md`, `docs/operations/rabbitmq-reverb.md`, `tests/Feature/HealthEndpointTest.php`. Nenhuma migration e nenhum endpoint HTTP criado/alterado; os comandos Artisan novos sao somente leitura ou alerta.

Testes novos: mismatch entre conexao de event engine/worker causa readiness 503; heartbeat de scheduler obrigatorio ausente causa 503; poison event e bloqueio expostos sem auto-resolucao; `messaging:uncertain` nao revela corpo/token nem modifica mensagem. Suite completa com PHP 8.3.30: **548 testes, 2.865 assertions, 0 falhas**. `git diff --check` sem erros; `bash -n` dos scripts passou.

## Evidencia local e dependencia do servidor real

No Windows local, `php -v` do PATH ainda e **8.2.12**; PHP 8.3.30 por caminho absoluto executa a aplicacao. O wrapper aceitou o binario 8.3.30 e rejeitou o PHP 8.2.12 com exit 1. `artisan config:show queue.default` mostra `sync` e `event_engine.connection` mostra `database` nesta configuracao local. `artisan schedule:list` mostrou dispatch, health, ERPRO, automations audit, billing, cart expiry e heartbeats, mas **nao prova que cron esta instalado**. `artisan health:ready --json` retornou `not_ready`: database failed (~2050 ms), cache ok, storage ok. O banco local configurado nao esta acessivel; portanto nao foi possivel consultar dados reais de `domain_events`, mensagens incertas ou failed_jobs. Quantidades reais sao **desconhecidas**, nao zero.

Sem acesso/autoridade aos hosts de staging/producao nesta execucao: nao foi validado FPM, cron, processos Supervisor, consumidores RabbitMQ, backlog/lag, Meta/Evolution reais, nem exercitados stop/restart controlados. `bash -n` dos dois scripts versionados passou pelo Git Bash local; executar novamente no Linux de staging antes de instalar. O procedimento seguro e criterios de aceite estao em `docs/operations/phase0b-staging-smoke.md`.

## Riscos classificados e futuras migrations (nao criadas)

- **P0 operacional (bloqueia aprovacao):** nao ha evidencia de staging para PHP 8.3 em FPM/cron/Composer/Workers, broker/consumers, heartbeats/readiness e smokes reais. Nao e um P0 de codigo confirmado; e gate de ambiente nao executado.
- **P1:** habilitacao manual de health flags pode ser configurada incorretamente em ambiente legado; comparar flags com modulos ativos durante deploy. `messaging:health` precisa de coleta/alerta pelo monitoramento existente para garantir acionamento humano. Queue lag de broker requer painel/metricas do RabbitMQ. Consultas de JSON para `delivery_uncertain` podem precisar indice se volume crescer.
- **P1:** poison event ainda exige operador e pode bloquear conversa indefinidamente se alertas nao forem atendidos; nao auto-skip. Mensagens uncertain exigem reconciliacao com provider.
- **P2:** `QUEUE_*` decorativas e `event_engine.queue` nominal devem ser consolidadas em rollout futuro compatível. A busca Meta por Phone Number ID e JSON continua sem indice/unique.
- **Schema futuro, sem autorizacao nesta fase:** receipts tecnicos de webhook, Phone Number ID indexado/unique apos auditoria de duplicados e backfill, quarantine/provider event receipts e eventualmente metricas persistentes/indice de reconciliação. Nenhuma migration criada agora.

## Gate

**FASE 0B: NAO APROVADA** — o codigo e a documentacao operacional foram preparados, mas o objetivo de comprovar a operacao real exige o smoke e a readiness 200 em staging com RabbitMQ/workers/scheduler/Meta/Evolution reais. A instalacao local retorna not_ready por DB indisponivel. Nao maquiar esse resultado.

**Pode iniciar FASE 1? NAO.** Primeiro executar o checklist de staging, corrigir qualquer divergencia real e anexar evidencia de PHP uniforme, consumidores, heartbeat, backlog, poison/uncertain e fluxos end-to-end. Nao iniciar a Fase 1 nesta execucao.
