# Baseline operacional de producao

## Health e readiness

- `GET /health/live` confirma somente que o processo HTTP responde.
- `GET /health/ready` valida database, cache, storage e, quando habilitado, a conexao de fila.
- `php artisan health:ready --json` executa os mesmos probes em deploys e supervisores e retorna exit code 1 quando nao estiver pronto.
- Os endpoints retornam apenas estado e latencia; mensagens de excecao e configuracao nunca sao expostas.
- Em producao, configure `HEALTH_QUEUE_REQUIRED=true`. A readiness retorna HTTP 503 se uma dependencia obrigatoria falhar ou se a fila estiver em `sync`/`null`.

Em `atendimento.felitalk.com.br`, PHP-FPM, workers e cron executam como www; o usuario SSH deploy_felitalk nao pertence ao grupo www e nao consegue sondar todo o storage privado. Execute o gate CLI como www por um executor administrativo controlado, em /www/wwwroot/atendimento.felitalk.com.br/current, com /www/server/php/83/bin/php artisan health:ready --json. Uma falha de permissao obtida como deploy_felitalk nao representa o estado do processo HTTP. Nunca corrija esse caso com chmod 777.

Use liveness para reiniciar processos travados e readiness para retirar uma instancia do balanceador. Nao use `/health/live` como criterio de liberacao de trafego.

## Correlacao

Toda resposta HTTP inclui `X-Request-ID` e `X-Correlation-ID`. Identificadores recebidos sao aceitos somente com 8 a 128 caracteres alfanumericos, ponto, `_` ou `-`; valores invalidos sao substituidos. Os mesmos campos entram no contexto dos logs.

Em containers ou processos supervisionados, configure `LOG_CHANNEL=stack` e `LOG_STACK=stderr_json`. Esse canal emite um evento JSON por linha, adequado para coleta centralizada. Nao registre tokens, payloads integrais de webhook ou URLs com credenciais.

## Entitlements e aliases

`Organization::hasFeature()` consulta o snapshot local da licença ERPRO. O controller de transcrição e os caminhos automáticos de fila e execução exigem `audio_transcription`; OCR exige `document_ocr`; análise de vendas por IA exige `ai` (chave legada `ai_summary`). O provider é verificado depois do entitlement, e jobs consultam novamente a licença antes de qualquer chamada cobrada.

Os aliases `whatsapp_meta` → `whatsapp-meta` e `audio_transcription` → `audio-transcription` são definidos em `event_engine.module_map` e consumidos por `ErproLicenseService`; `attendance` lê `conversations` via `config/features.php`; `automation` lê `automation_advanced` no catálogo local. Não existe mapeamento comprovado de `automation_advanced` para `automacao` no snapshot ERPRO atual. Não renomear ou liberar essa permissão por inferência; confirmar o slug no ERPRO e acrescentar alias compatível em ambos os lados antes de ativá-la.

E-mail transacional: a instância WhatsApp pode ter Brevo SMTP/API próprio, mesmo se o canal WhatsApp estiver inativo. Sem instância de e-mail configurada, `InstanceMailService` usa a API Brevo global da plataforma quando `BREVO_API_KEY` e remetente estão configurados; somente se ambos faltarem usa o mailer Laravel. `MAIL_MAILER=log` nunca entrega e-mail. Em 24/09/2026, o tenant sem instância de e-mail caía nesse mailer e exibia o aviso de reenvio sem entrega; o fallback Brevo foi adicionado com teste. A resposta HTTP 201 da Brevo comprova aceitação pela API, não entrega na caixa postal; conferir o status no painel Brevo para homologação.

## Perfil de workers

Producao deve usar RabbitMQ e `QUEUE_CONNECTION=rabbitmq`. Jobs sao publicados depois do commit de banco para impedir consumo de estado ainda nao confirmado. No event engine atual, as filas efetivamente publicadas sao `events` e `automations`; retries, OCR e outros jobs de fundo usam `default`, pagamentos usam `payments`, e transcricoes usam `transcriptions` (configuravel por `OPENAI_TRANSCRIPTION_QUEUE`). Os templates em `deployment/supervisor` consomem esses nomes. `QUEUE_MESSAGES`, `QUEUE_WEBHOOKS`, `QUEUE_AI`, `QUEUE_MEDIA` e `QUEUE_NOTIFICATIONS` existem em `config/operations.php`, mas nao mudam o roteamento dos jobs atuais. Nao altere os nomes em producao apenas por essas variaveis; uma futura consolidacao deve alinhar produtor e Supervisor no mesmo deploy.

Separe processos para que IA ou midia nao bloqueiem mensagens:

```bash
/bin/bash deployment/php83-exec.sh artisan queue:work rabbitmq --queue=events --sleep=1 --tries=1 --timeout=180 --max-time=3600
/bin/bash deployment/php83-exec.sh artisan queue:work rabbitmq --queue=automations --sleep=1 --tries=1 --timeout=180 --max-time=3600
/bin/bash deployment/php83-exec.sh artisan queue:work rabbitmq --queue=default --sleep=1 --tries=2 --timeout=180 --max-time=3600
/bin/bash deployment/php83-exec.sh artisan queue:work rabbitmq --queue=payments --sleep=1 --tries=2 --timeout=180 --max-time=3600
/bin/bash deployment/php83-exec.sh artisan queue:work rabbitmq --queue=transcriptions --sleep=1 --tries=2 --timeout=180 --max-time=3600
```

Supervisione todos os processos com reinicio automatico e execute `php artisan queue:restart` no deploy. `CaptureInboundConversationAttachment` usa a fila existente `default`, com tenant explícito, lock, tentativas limitadas e publicação pós-commit. Jobs que esgotam tentativas devem permanecer em `failed_jobs`; investigue e reexecute apenas apos corrigir a causa. Nao use retry infinito para eventos envenenados.

## Validacao de deploy

1. Execute migrations compativeis com a versao anterior.
2. Gere assets com `npm ci && npm run build`.
3. Execute `php artisan optimize` e reinicie workers/Reverb.
4. Confirme HTTP 200 em `/health/ready` antes de liberar trafego.
5. Confirme consumo e latencia das filas separadamente no monitoramento do broker.

## Evidencia local de 14/09/2026

- PHP 8.3.30: 393/393 testes aprovados, 2.270 assertions, 0 ignorados e sem skips artificiais.
- Vite 8.2.2: build de producao aprovado e manifest coerente com as views.
- MySQL 8.4.3: 60 migrations aplicadas do zero em banco temporario, resultando em 78 tabelas, 517 indices e 179 chaves estrangeiras.
- Banco local existente: nenhuma migration aplicada durante a validacao; 5 permanecem pendentes e exigem backup/restore testado antes do deploy.

Esta evidencia fecha o baseline local, mas nao substitui o gate de staging com RabbitMQ, Redis/cache compartilhado, Reverb, storage real, providers WhatsApp e testes de falha/recuperacao.

## Fase 0B — matriz do roteamento efetivo (22/09/2026)

O Supervisor versionado usa RabbitMQ explicitamente. `QUEUE_CONNECTION` alimenta os jobs sem `onConnection`; `EVENT_ENGINE_CONNECTION` alimenta `ProcessDomainEvent` e `DeliverDomainEvent`. Ambos **devem** ser `rabbitmq` neste perfil. Os nomes abaixo foram confirmados nos construtores/dispatchers, nao inferidos de `.env.example`.

| Componente/produtor | Conexao | Fila | Consumidor versionado | Obrigatoriedade | Check |
| --- | --- | --- | --- | --- | --- |
| `ProcessDomainEvent`, `messaging:dispatch` | `EVENT_ENGINE_CONNECTION` | `events` | `felitalk-events` | CORE quando event engine ativo | `event_queue`, `event_worker`, scheduler |
| `DeliverDomainEvent`, entregas recuperadas | `EVENT_ENGINE_CONNECTION` | `automations` | `felitalk-automation` | CORE no perfil event engine | `event_queue`, `automation_worker`, scheduler |
| `RetryWhatsappOutboundMessage`, OCR, analise IA, ERPRO refresh, emails de ativacao | `QUEUE_CONNECTION` (retry local `sync` usa `database`) | `default` | `felitalk-background` | CORE neste perfil | `queue`, `background_worker` |
| `ProcessAsaasWebhook` | `QUEUE_CONNECTION` | `payments` | `felitalk-payments` | FEATURE REQUIRED se webhook Asaas habilitado; baseline exige por seguranca | `payment_worker` |
| `ProcessConversationAudioTranscription` | `QUEUE_CONNECTION` | `OPENAI_TRANSCRIPTION_QUEUE` (`transcriptions`) | `felitalk-transcriptions` | FEATURE REQUIRED se transcricao habilitada | `transcription_worker` |
| `ConversationChanged` broadcast | `EVENT_ENGINE_CONNECTION`/broadcast | `realtime` | `felitalk-realtime` | OPTIONAL no perfil AJAX | `realtime_worker` somente com broadcast |
| Reverb | processo proprio | — | `felitalk-reverb` | OPTIONAL no perfil AJAX | `reverb` somente quando habilitado |
| Scheduler | cron `schedule:run` | — | `deployment/felitalk-scheduler.cron.example` | CORE | `scheduler` heartbeat |

Todos os templates Supervisor usam `deployment/php83-exec.sh` e o ponteiro `/www/wwwroot/atendimento.felitalk.com.br/current`. O wrapper escolhe `FELITALK_PHP_BIN` ou `/www/server/php/83/bin/php`, verifica PHP >=8.3 e recusa iniciar com versao menor. Validar o PHP-FPM separadamente no host; o wrapper nao controla FPM. Supervisor atual: `numprocs=1` para as cinco filas base, `tries=1` em events/automations e `tries=2` nas outras; `stopwaitsecs=185` para workers de 180 s. Realtime opcional ja tinha `numprocs=2`, timeout 30 s e stopwaitsecs 35. Nao alterar esses numeros sem medicao. Logs ficam em `storage/logs/*-worker.log`; `autorestart=true` e `autostart=true` em todos.

`config/operations.php` ainda declara `QUEUE_MESSAGES`, `QUEUE_WEBHOOKS`, `QUEUE_AI`, `QUEUE_MEDIA` etc., mas os jobs atuais nao as consomem. `config/event_engine.php` declara `queue=events`, enquanto o job usa o literal `events`; a configuracao nominal nao roteia o job. Nao trocar nomes em producao isoladamente. `messaging:work` e uma ferramenta local e usa somente a conexao do event engine, portanto nao substitui os processos Supervisor separados. O retry automatico em ambiente `sync` escolhe `database`, outra razao para nao usar `sync` em producao.

## Readiness por capacidade

`database`, `cache` e `storage` sao CORE REQUIRED. Em staging/producao, `queue` exige a conexao configurada (`rabbitmq` no perfil versionado), `event_queue` exige que event engine e fila padrao sejam a mesma conexao e sonda a fila `events`; scheduler, events, automations e background requerem heartbeats frescos. `event_queue`, events e automations dependem de `EVENT_ENGINE_ENABLED`; nao desabilitar esse flag para obter readiness verde. `payment_worker` e FEATURE REQUIRED quando Asaas estiver em uso e fica requerido por padrao no baseline para evitar falso ready com webhook Asaas ativo. `transcription_worker` e FEATURE REQUIRED quando `OPENAI_TRANSCRIPTION_ENABLED=true`. Reverb/realtime sao OPTIONAL no perfil AJAX e devem ser habilitados no health quando o broadcast estiver ativo. Checks de worker e scheduler usam `HEALTH_HEARTBEAT_TTL_MINUTES` (padrao 5). O check da fila confirma acesso ao broker, nao prova consumo; heartbeat confirma consumo da fila.

`messaging:health` e diagnostico operacional separado de `/health/ready`: um poison event isolado nao deve retirar todos os tenants do balanceador. Ele retorna exit code 1 e log seguro se atingir limiares `HEALTH_FAILED_EVENTS_THRESHOLD`, `HEALTH_BLOCKED_EVENTS_THRESHOLD`, `HEALTH_UNCERTAIN_MESSAGES_THRESHOLD` ou `HEALTH_STALE_MESSAGES_THRESHOLD`; idade configurada por `HEALTH_STALE_MESSAGE_MINUTES`. O scheduler o executa a cada cinco minutos. Monitore seu exit code/log. Os checks HTTP permanecem sanitizados e retornam 503 para dependencias obrigatorias indisponiveis.

## Scheduler, falhas e comandos seguros

Instalar **um** cron `schedule:run` por instalacao usando o exemplo versionado; confirmar que nao haja outro cron duplicado. Rotinas agendadas: `messaging:dispatch` e `events:expire-carts` a cada minuto; heartbeat do scheduler e jobs de heartbeat de workers a cada minuto; `messaging:health` a cada cinco minutos; `erpro:sync` a cada quinze; auditoria de credenciais de automacao diaria; `billing:renew` diario as 06:00. Sem scheduler, event/delivery pendentes podem nao ser recuperados e expiracoes deixam de ocorrer. Readiness deve passar a 503 apos o TTL se o heartbeat parar.

Em 24/09/2026, o processo Supervisor `schedule:work` foi removido. A verificação dos crons do aaPanel revelou que o `schedule:run` observado inicialmente era de outro site. Foi instalado exatamente um cron FeliTalk no crontab do usuario `www`, agora apontando para `current` e `shared/storage/logs`. Os heartbeats expiraram no intervalo sem acionador e voltaram a `ready` após o primeiro ciclo do cron. Não criar um segundo cron no aaPanel.

O cutover inicial para `current -> releases/60e6f2f33e085eac6cc4f1602f51c575390117d7` passou em HTTP readiness, revisão pública/PHP, CLI como `www` e processos Supervisor RUNNING. O script de bootstrap guardou Nginx, cron e perfis anteriores sob `/home/deploy_felitalk/felitalk-cutover-<SHA>`; duas tentativas anteriores foram revertidas automaticamente quando os gates não passaram a tempo. Depois do cutover, o Nginx foi restringido a TLS 1.2/1.3 e HTTP 301 para HTTPS; configuração anterior em `nginx-before-hardening.conf` no mesmo diretório. O `public/` atual não contém ZIP nem `meta.php` da árvore antiga. Não apagar a árvore antiga até concluir retenção e auditoria.

O workflow `.github/workflows/main.yml` constrói, testa, empacota e chama `deployment/deploy-release.sh` após push na `main`, usando o ambiente GitHub existente `Prod`. Em 27/09/2026 o operador informou que cadastrou `FELITALK_DEPLOY_SSH_KEY`, `FELITALK_DEPLOY_KNOWN_HOSTS`, `FELITALK_DEPLOY_HOST` e confirmou login local como `deploy_felitalk`; uma execução real observada ainda é necessária, pois o bootstrap manual não prova o pipeline GitHub. Secrets FTP legados não são usados. O executor administrativo restrito do release requer provisionamento prévio conforme `docs/operations/attachments-hotfix-consolidation.md`; sem ele o deploy aborta antes de migrations/troca do symlink. O backup restaurado em isolamento está em `docs/operations/restore-drill-2026-09-24.md`; backup externo automático e retenção ainda são pendências.

O pacote de release exclui `storage/`, `.env` e os arquivos legados `felitalk-*.tar.gz` da raiz, que existem no histórico Git mas não pertencem ao código executável. O script remoto também recusa um pacote que contenha esses caminhos.

O primeiro deploy após o cutover expôs dois requisitos do host: o diretório raiz do site precisa permitir ao grupo `deploy_felitalk` criar/trocar o symlink `current` (`www:deploy_felitalk`, modo `775`), e o FastCGI **deste site** deve passar `$realpath_root` em `SCRIPT_FILENAME` para que o PHP-FPM use o caminho físico da release. O ajuste foi aplicado com `deployment/configure-fastcgi-realpath.py`, criando snippets isolados em `/www/server/panel/vhost/felitalk-fastcgi/`; não alterou os snippets globais de outros sites. Sem isso, o arquivo público mudava de SHA e o endpoint PHP mantinha o SHA anterior por cache. `deployment/harden-felitalk-nginx.py` documenta o ajuste TLS/HTTP. Ambos são scripts de configuração de uso único, não etapas de cada deploy; o aaPanel pode sobrescrever o include do site ao salvar sua configuração, então revalidar após alterações pelo painel. A release `9d05592df01c33accb0b2d656db848578d81f2bd` passou pelo script atômico, com `/health/release`, marcador estático e as três páginas públicas legais em HTTP 200. As tentativas anteriores falharam no gate de revisão e restauraram `current` sem rollback de migrations.

Comandos de inspeção (nao enviam mensagens):

```bash
/bin/bash deployment/php83-exec.sh artisan messaging:status
/bin/bash deployment/php83-exec.sh artisan messaging:inspect EVENT_ID
/bin/bash deployment/php83-exec.sh artisan messaging:uncertain --minutes=15 --limit=100
/bin/bash deployment/php83-exec.sh artisan messaging:uncertain --include-failed --limit=100
/bin/bash deployment/php83-exec.sh artisan messaging:health
/bin/bash deployment/php83-exec.sh artisan queue:failed
```

`messaging:status` mostra failed events, idade, organizacao/conversa e quantidade de posteriores bloqueados. `messaging:inspect` mostra evento e eventual mensagem ligada, sem payload. `messaging:uncertain` lista IDs, provider, external ID, idade, estado e apenas codigo/razao segura do erro; inclui `delivery_uncertain` e `sending/pending` antigos. Use `--include-failed` para localizar tambem mensagens `failed`; nao se presume que todo `failed` seja outcome_unknown.

Fontes de falha nao sao equivalentes: `failed_jobs` guarda falha de infraestrutura/execucao do job; `domain_events.status=failed` guarda falha logica do evento, que bloqueia ordering; `event_deliveries.status=failed` indica entrega de automacao; `conversation_messages.status=failed` indica envio rejeitado/erro; `sending`/`delivery_uncertain` indica resultado externo desconhecido. Um failed job pode ou nao ter evento/mensagem relacionada. Inspecione o tipo/ID do job com `queue:failed`, correlacione com `messaging:inspect` e nunca execute `queue:retry all` para jobs de envio. Nao imprima payload serializado de failed_jobs ou payload de cliente em tickets.

Poison event: antes de `messaging:resolve ID retry`, inspecionar a conversa, a mensagem e efeitos ja ocorridos no provider/n8n. `retry` apenas quando o efeito parcial foi excluido ou reconciliado; um replay pode repetir efeito externo. `skip` marca o evento como concluido e libera os posteriores **sem executar o efeito omitido**; registrar justificativa em incidente e comunicar o impacto. `message.send_requested` nao aceita retry pelo comando: confirmar no provider e usar skip apos verificacao. Nao ha auto-skip nem retry cego.

Delivery incerto: procurar primeiro por external ID no provider e pelo webhook de status. Se confirmado, aguardar/conciliar status; se nao for possivel provar que nao saiu, manter `delivery_uncertain` e escalar. Somente operador autorizado pode decidir reenviar individualmente apos evidencia de nao entrega. `messaging:uncertain` e somente leitura e **nao** coloca mensagens em pending. Nao usar `queue:retry all` nem atualizar SQL manualmente para `pending`.

## Checklist executavel de staging e producao

Execute como usuario da aplicacao na release publicada; nao cole secrets em terminal/ticket. Substitua host nos exemplos HTTP. Registro de resultados e horarios deve acompanhar o deploy.

```bash
php -v  # detectar PATH divergente; nao usar este binario se estiver em 8.2
/bin/bash deployment/php83-exec.sh -v
/bin/bash deployment/php83-exec.sh artisan about
/bin/bash deployment/php83-exec.sh artisan config:show queue.default
/bin/bash deployment/php83-exec.sh artisan config:show event_engine.connection
/bin/bash deployment/php83-exec.sh artisan health:ready --json
/bin/bash deployment/php83-exec.sh artisan messaging:status
/bin/bash deployment/php83-exec.sh artisan messaging:uncertain --minutes=15
/bin/bash deployment/php83-exec.sh artisan messaging:health
/bin/bash deployment/php83-exec.sh artisan queue:failed
/www/server/panel/pyenv/bin/supervisorctl -c /etc/supervisor/supervisord.conf status
crontab -u www -l
curl -fsS https://SEU_HOST/health/live
curl -fsS https://SEU_HOST/health/ready
```

Verificar PHP-FPM via configuracao do pool/servico no host (sem alterar arquivo nao versionado); Composer com o mesmo binario PHP 8.3; cron instalado conforme `deployment/felitalk-scheduler.cron.example`; ultimo heartbeat de scheduler e workers dentro do TTL; RabbitMQ conexao/vhost, `events`, `automations`, `default`, `payments`, `transcriptions`, consumers e backlog/lag no painel do broker. `queue:failed` e `messaging:health` devem ser avaliados, nao ignorados. `artisan about`/`config:show` podem revelar ambiente: compartilhar somente trechos sem credenciais. Checar banco, cache e storage via `health:ready`; nao forcar 200. Habilitar checks de payment/transcription/realtime conforme recursos realmente ativos.

Smoke de staging requer numeros e tenants de teste, sem clientes reais: Evolution inbound telefone→webhook autenticado→evento→worker→conversa→frontend e outbound frontend→evento→worker→entrega; Meta inbound com HMAC valido e invalido, GET verification, redelivery idempotente, revogacao de entitlement; Meta outbound com entrega real. Confirmar eventos/mensagens/IDs sem payload integral. Em janela controlada, parar **apenas staging** `felitalk-events`, esperar TTL, exigir 503 em ready, religar e confirmar drenagem; repetir com cron/scheduler e com RabbitMQ indisponivel. Testar revogacao entre enqueue e worker, duplicata de webhook e outcome_unknown sem retransmissao. Nao executar parada de servicos em producao como teste. O teste de HMAC invalido pode ser reproduzido em staging com fixture sanitizada; nunca usar App Secret no comando ou em logs.

FPM, cron, Supervisor, broker, fila/consumers, Meta/Evolution reais e latencia de ponta a ponta dependem do host de staging/producao. A evidencia local de SQLite/PHP nao comprova esses itens.
