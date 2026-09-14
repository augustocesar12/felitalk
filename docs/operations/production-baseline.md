# Baseline operacional de producao

## Health e readiness

- `GET /health/live` confirma somente que o processo HTTP responde.
- `GET /health/ready` valida database, cache, storage e, quando habilitado, a conexao de fila.
- `php artisan health:ready --json` executa os mesmos probes em deploys e supervisores e retorna exit code 1 quando nao estiver pronto.
- Os endpoints retornam apenas estado e latencia; mensagens de excecao e configuracao nunca sao expostas.
- Em producao, configure `HEALTH_QUEUE_REQUIRED=true`. A readiness retorna HTTP 503 se uma dependencia obrigatoria falhar ou se a fila estiver em `sync`/`null`.

Use liveness para reiniciar processos travados e readiness para retirar uma instancia do balanceador. Nao use `/health/live` como criterio de liberacao de trafego.

## Correlacao

Toda resposta HTTP inclui `X-Request-ID` e `X-Correlation-ID`. Identificadores recebidos sao aceitos somente com 8 a 128 caracteres alfanumericos, ponto, `_` ou `-`; valores invalidos sao substituidos. Os mesmos campos entram no contexto dos logs.

Em containers ou processos supervisionados, configure `LOG_CHANNEL=stack` e `LOG_STACK=stderr_json`. Esse canal emite um evento JSON por linha, adequado para coleta centralizada. Nao registre tokens, payloads integrais de webhook ou URLs com credenciais.

## Perfil de workers

Producao deve usar RabbitMQ e `QUEUE_CONNECTION=rabbitmq`. Jobs sao publicados depois do commit de banco para impedir consumo de estado ainda nao confirmado. Os nomes das filas podem ser configurados por `QUEUE_MESSAGES`, `QUEUE_EVENTS`, `QUEUE_WEBHOOKS`, `QUEUE_AUTOMATION`, `QUEUE_AI`, `QUEUE_MEDIA`, `QUEUE_NOTIFICATIONS` e `QUEUE_PAYMENTS`.

Separe processos para que IA ou midia nao bloqueiem mensagens:

```bash
php artisan queue:work rabbitmq --queue=messages,webhooks --sleep=1 --tries=3 --backoff=5,30,120 --timeout=120 --max-time=3600
php artisan queue:work rabbitmq --queue=events,notifications --sleep=1 --tries=3 --backoff=5,30,120 --timeout=120 --max-time=3600
php artisan queue:work rabbitmq --queue=automation,payments --sleep=1 --tries=3 --backoff=10,60,300 --timeout=180 --max-time=3600
php artisan queue:work rabbitmq --queue=ai,media,transcriptions --sleep=1 --tries=3 --backoff=30,120,600 --timeout=300 --max-time=3600
```

Supervisione todos os processos com reinicio automatico e execute `php artisan queue:restart` no deploy. Jobs que esgotam tentativas devem permanecer em `failed_jobs`; investigue e reexecute apenas apos corrigir a causa. Nao use retry infinito para eventos envenenados.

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
