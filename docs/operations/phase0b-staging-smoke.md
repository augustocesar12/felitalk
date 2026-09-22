# Fase 0B — smoke de staging (somente ambiente de teste)

Nao executar paradas de worker, scheduler ou RabbitMQ em producao. Usar dois tenants e dois numeros controlados, uma instancia Evolution e uma Meta, nenhuma conversa de cliente real. Registrar horario, release, IDs de evento/mensagem, latencia e resultado; nunca registrar App Secret, token, chave de API, corpo integral ou telefone completo. Confirmar backup/rollback operacional antes dos testes de falha.

## Preflight

1. Validar PHP CLI, FPM, cron e Supervisor >=8.3; `deployment/php83-exec.sh -v`, `artisan about` e `supervisorctl status` conforme `production-baseline.md`.
2. `health/live` deve responder 200 e `health/ready` deve responder 200 **antes** dos testes. Confirmar `QUEUE_CONNECTION=EVENT_ENGINE_CONNECTION=rabbitmq` por `config:show` seguro, cinco filas base com consumers e scheduler/worker heartbeats dentro do TTL.
3. Executar `messaging:status`, `messaging:uncertain`, `messaging:health` e `queue:failed`; documentar a linha de base. Se ja houver poison ou outcome_unknown, triagem antes de iniciar.

## Caminhos felizes

| Caso | Acao controlada | Evidencia de aceite |
| --- | --- | --- |
| Evolution inbound | Enviar texto do telefone de teste ao numero Evolution. | Webhook autenticado, `message.received` unico, worker `events` processa, conversa/mensagem aparecem no frontend; organizacao correta. |
| Evolution outbound | Responder pelo frontend. | `message.send_requested` unico, `pending→sending→sent`, ID externo e recebimento no telefone de teste. |
| Meta GET | Validar challenge com o fluxo de verificacao da Meta em staging. | Challenge correto; token incorreto retorna 403. Nao expor verify token. |
| Meta inbound | Enviar texto do telefone de teste ao numero Meta. | HMAC aceito, evento unico, worker processa, conversa aparece. Repetir delivery do mesmo evento assinado: nenhuma segunda mensagem/auto reply. |
| Meta HMAC invalido | Enviar fixture sanitizada com assinatura propositalmente incorreta. | HTTP 401, log seguro de auth failure, nenhum dado de atendimento. Nao colocar segredo no shell. |
| Meta outbound | Responder pelo frontend. | Um unico envio via worker e status/receipt correspondente. |

## Falhas controladas

Executar cada caso em janela isolada, restaurando o componente imediatamente. O comando exato de parada deve ser aprovado pelo operador de staging; nunca usar `queue:retry all` nem limpar filas para "destravar" o teste.

| Caso | Acao | Aceite e recuperacao |
| --- | --- | --- |
| Events worker ausente | Parar apenas `felitalk-events` em staging; aguardar `HEALTH_HEARTBEAT_TTL_MINUTES` + 1 minuto. | `health/ready` 503 com `event_worker=failed`; eventos pendentes nao somem. Reiniciar, esperar drenagem, confirmar 200. |
| Scheduler ausente | Suspender somente cron de staging por mais que TTL + 1 minuto. | `scheduler=failed` em ready; ao reativar, `messaging:dispatch` recupera pendentes e heartbeat volta. |
| RabbitMQ indisponivel | Isolar a conexao de staging em janela aprovada, sem afetar outros sistemas. | `queue`/`event_queue=failed`, HTTP 503. Restaurar broker e verificar consumidores/backlog. |
| Entitlement revogado | Enfileirar uma resposta, segurar worker, revogar entitlement de atendimento ou provider no tenant de teste, religar worker. | Nenhuma chamada externa; mensagem falha/denial auditavel. Reativar entitlement depois da verificacao. |
| Webhook duplicado | Reentregar a mesma fixture assinada. | Mesmo provider ID e apenas uma mensagem/evento; sem segundo menu, cobrança ou resposta. |
| Outcome unknown | Simular timeout apos aceite do provider no ambiente controlado ou usar fault injection aprovada. | `sending`/`delivery_uncertain` visivel em `messaging:uncertain`; nenhum reenvio automatico; reconciliar consultando o provider. |
| Poison event | Induzir uma falha reversivel em evento de teste seguido de outro na mesma conversa. | `messaging:status` mostra idade, tenant, conversa e bloqueados; `messaging:inspect` identifica o caso. Operador decide `retry` ou `skip` somente apos verificar efeitos parciais. |

Ao final, executar o checklist de `production-baseline.md`, verificar `failed_jobs`, failed/blocked domain events, deliveries, mensagens antigas, backlog e lag. Anexar evidencias sanitizadas ao aceite de staging. Um resultado local com SQLite/HTTP fake nao substitui estas provas.
