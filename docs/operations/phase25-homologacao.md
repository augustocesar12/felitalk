# Fase 2.5 — Procedimento de homologação

## Limite de acesso

Este roteiro foi preparado localmente. Sua existência não autoriza execução em aaPanel, GitHub autenticado, FeliTalk autenticado, SSH, servidores, Meta ou gateways. Obter autorização explícita do ambiente e da operação antes desses passos.

## Perfil de produção e PHP

Usar `deployment/production-ajax.env.example` como referência, preservando segredos existentes. RabbitMQ e workers continuam independentes do polling AJAX. Não usar `sync` como padrão produtivo.

Confirmar PHP 8.3 em CLI, PHP-FPM, cron, Supervisor e deploy. Os templates apontam explicitamente para `/www/server/php/83/bin/php`; confirmar esse caminho no ambiente autorizado. O PHP padrão da máquina de desenvolvimento ainda era 8.2; os testes foram executados com PHP 8.3.30 por caminho absoluto.

| Trabalho real no código | Fila atual | Processo |
| --- | --- | --- |
| ProcessDomainEvent e envio via eventos | events | felitalk-events |
| DeliverDomainEvent | automations | felitalk-automation |
| ProcessAsaasWebhook | payments | felitalk-payments |
| OCR, análise comercial IA, retries | default | felitalk-background |
| Transcrição | services.openai.transcription_queue, padrão transcriptions | felitalk-transcriptions |
| Pós-processamento de mídia | revisar caminho executado; parte usa default ou afterResponse | background / processo HTTP |

Não existem filas isoladas OCR/AI/media/retries em todos os jobs atuais. Criar nomes de filas no Supervisor não altera o destino dos jobs. Revisar timeout e retry-after do broker; manter tasks demoradas separadas de payments. Dimensionamento inicial de processos não é resultado de carga.

O scheduler publica heartbeats para os processos críticos habilitados. O heartbeat realtime deixou de ser enfileirado quando broadcast está desativado. Readiness adicional para background/payments/transcriptions é opt-in conforme módulos provisionados.

## Carga progressiva

Arquivo: `scripts/load/polling.k6.js`. Requer k6 instalado e 200 sessões sintéticas distintas, obtidas somente no ambiente autorizado. O script não efetua login nem imprime cookies.

Formato do arquivo não versionado de sessões:

```json
[
  {"cookie":"cookie_da_sessao_sintetica", "cursor":0, "conversation_id":123, "after_id":456}
]
```

Repetir até 200 operadores independentes. Não usar cookies de produção reais em arquivos versionados. O `conversation_id` é opcional para comparar inbox-only e chat aberto. O cenário não contém tráfego real de provider; mudanças devem ser geradas por fixtures sintéticas no ambiente de carga.

```bash
k6 run -e BASE_URL=https://ambiente-autorizado.example \
  -e AUTHORIZED_TARGET=https://ambiente-autorizado.example \
  -e SESSIONS_FILE=/caminho/seguro/sessoes.json \
  --summary-export=/caminho/seguro/polling-summary.json scripts/load/polling.k6.js
```

Executa patamares 10, 25, 50, 100 e 200 operadores, 60 segundos por patamar com separação de 15 segundos. Esses tempos são um roteiro inicial; ampliar a janela para estabilidade e aquecimento conforme o ambiente. Cada operador espera 2 segundos após o ciclo e usa backoff em falha. A execução serial de feed e mensagens aproxima o coordenador real, mas não é uma reprodução de DOM, aba oculta ou aparelho móvel.

Taxa teórica de inbox somente, antes de considerar duração das requisições:

| Operadores | GET sync/s |
| ---: | ---: |
| 10 | 5 |
| 25 | 12,5 |
| 50 | 25 |
| 100 | 50 |
| 200 | 100 |

Chat aberto também consulta mensagens; medir separadamente. Essas taxas são projeções, não medições.

Coletar simultaneamente:

- requests/s, p50/p95/p99, HTTP failures, erros funcionais, bytes;
- PHP-FPM active/idle workers, listen queue, max children reached;
- CPU/RAM do host e dos processos PHP;
- CPU do MySQL, conexões ativas, Threads_running, Slow_queries;
- tempos de consultas e planos EXPLAIN;
- tamanho e tempo de escrita dos logs de métricas;
- lag de eventos, tamanho de fila e jobs falhos.

Não alterar o intervalo de 2 segundos antes de medir. Incluir pelo menos um cenário com mudanças, um vazio, uma recuperação de cursor e outro com falhas temporárias. Interromper a carga se houver impacto fora do ambiente de teste.

## Índices, crescimento e retenção

Executar `scripts/load/mysql-sync-audit.sql` somente no MySQL autorizado, com IDs de fixtures representativas. O índice existente `(organization_id, id)` atende ao predicado principal; `(organization_id, conversation_id, id)` existe para consultas por conversa. EXPLAIN real ainda é obrigatório; a presença do índice não prova o plano escolhido.

```bash
php artisan sync:retention ORGANIZATION_ID
php artisan sync:retention ORGANIZATION_ID --before=YYYY-MM-DD
```

Sem `--purge`, os comandos apenas medem e estimam os registros elegíveis. Medir rows/hour e rows/day durante dias representativos. Tirar snapshots de DATA_LENGTH + INDEX_LENGTH no MySQL para estimar crescimento diário; não equiparar tamanho JSON a armazenamento físico. Fragmentação e reaproveitamento de páginas interferem.

Escolher a janela depois de observar crescimento e tempo máximo de ausência dos operadores. Não foi definido prazo padrão. O purge não foi agendado nem executado em banco operacional.

```bash
php artisan sync:retention ORGANIZATION_ID --before=YYYY-MM-DD --purge
```

O purge exige organização e data passada explícitas, remove um prefixo de IDs e avança o watermark na mesma transação. Um prefixo muito grande pode segurar locks e gerar undo/redo; medir lotes em homologação antes de habilitar operação recorrente. Executar apenas após backup e política aprovada. Exclusão só é recuperável por backup.

## Cursor e snapshot

- Cursor anterior ao watermark ou ao primeiro registro retido recebe `requires_full_sync`.
- Cursor zero inicia um cliente novo; o navegador solicita `full_sync=1` na inicialização.
- Mesmo com feed totalmente purgado, o watermark persiste e detecta clientes antigos.
- `full_sync=1` recompõe 20 cards da página autorizada, filtros e não lidos.
- O cursor do snapshot é capturado antes dos cards; mudanças posteriores seguem pelo incremental.
- A conversa ativa solicita até 50 mensagens visíveis e renova status, responsável e SLA sem reload.
- Consultas incrementais de mensagens são limitadas a 100 itens, com continuação imediata.
- Versões das mensagens observadas evitam retransmitir HTML inalterado.

Testar também revogação de permissões, exclusão, registros fora do filtro e expiração durante uso. O filtro raro `outside_hours` ainda precisa varrer candidatos no snapshot; medir seu custo com volume real.

## Monitoramento AJAX

```bash
php artisan sync:metrics --hours=24
```

O middleware mede feed e últimas mensagens, incluindo queries executadas nos middlewares. Os arquivos `storage/logs/sync-YYYY-MM-DD.jsonl` contêm contadores por requisição, duração, DB duration, query count, response bytes e status. Não incluem SQL, cookies, textos de mensagens ou IDs de usuários.

O relatório soma contadores e calcula percentis por histogramas com resolução de 1 ms, 1 consulta e 1 KiB; informa bucket de overflow. São aproximações por limite superior do bucket. A medição PHPUnit utiliza percentis exatos da amostra pequena.

Centralizar arquivos de todos os nós para métricas agregadas. Dimensionar rotação e espaço: logar cada polling adiciona I/O. O período dos logs usa a política já configurada; não confundir com retenção do change feed. Definir alertas após baseline de latency/error rate e acompanhar logs existentes de provider send/webhook, failed_jobs e heartbeats. Uma plataforma central de alertas ainda precisa ser provisionada.

## Sessões, aparelhos e providers

Após autorização, testar 2, 4 e 8 usuários e posteriormente quatro cidades/redes. Cobrir inbound/outbound, assignment, transferência, não lidos, mudança de rede, offline, segundo plano, retorno e concorrência.

Em aparelho real: chat fullscreen, compositor fixo, teclado, safe area, botão voltar, contexto separado, SLA, oportunidade e timeline. No fim do histórico, append/autoscroll; durante leitura, posição preservada e aviso de novas mensagens. Som permanece desligado por padrão.

Nos providers Meta e Evolution: texto, imagem, documento, áudio, reply, status, erro e retry. Nenhum desses testes reais foi executado nesta fase local.

## Backup e restauração

Não foi acessado backup operacional. Em ambiente autorizado, produzir dump consistente, registrar timestamp e checksum, restaurar em schema/instância isolados sem webhooks/cron/workers ativos, comparar contagens e executar verificação funcional. Nunca apontar um restore test ao banco ativo.

Registrar início/fim, volume, erros, contagens, integridade referencial e anexos disponíveis. **RPO** é a perda de dados tolerada no tempo; **RTO** é o tempo tolerado para recuperação. Ambos precisam de decisão operacional; tempo real de restauração está pendente, sem valores presumidos.

## Rollback

Preservar release anterior, assets, `.env` e backup consistente antes de migrar. Publicar a migration de watermarks/preferência antes do código que consulta a tabela. Após rollback de código, manter essas estruturas aditivas até confirmar que nenhum processo novo está ativo; não executar rollback destrutivo de migration automaticamente.

O rollback preferido é para o release AJAX anterior. Reverb não deve voltar a ser requisito. Preservar RabbitMQ e workers. Parar consumidores antes de restauração de banco e impedir reenvio de efeitos externos. Validar readiness, recebimento, envio e snapshot depois da reversão.
