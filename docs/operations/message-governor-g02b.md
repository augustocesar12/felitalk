# Message Governor G0.2-B — deduplicação atômica

Implementação e testes locais, sem ativação ou envio real. A G0.2-B não antecipa fail-open, prioridades high/critical, menus ou as demais subfases.

## Corrida reproduzida

Antes da correção, dois processos PHP independentes avaliaram duas mensagens `pending` de IDs distintos, mesmo tenant/instância/conversa/fingerprint. A barreira de teste os reteve após a primeira avaliação; nenhum havia executado o claim. No MySQL 8.4.3 descartável, o resultado foi **2 chamadas ao provider fake e 2 mensagens `sent`**. O claim antigo só serializava tentativas do *mesmo* ID. A consulta de duplicatas não possuía transação nem lock compartilhado com a transição `pending → sending`.

## Garantia implementada

Para texto elegível com deduplicação efetiva `ENFORCE`, o dispatch avalia normalmente e, antes de autorizar o envio, executa uma segunda avaliação dentro de uma transação curta. A transação bloqueia a linha da conversa por chave primária e `organization_id`, grava a decisão e faz o claim `pending → sending`. O commit ocorre **antes** da chamada ao provider. Um segundo worker da mesma conversa só pode avaliar a duplicidade após o primeiro commit e, então, encontra a mensagem `sending`. O mesmo teste passou com **1 `sent`, 1 `suppressed/duplicate_within_window` e 1 chamada ao provider fake**. Conversas distintas concorrentes tiveram 2 envios.

O bloqueio é por conversa, não global. Mesmo texto em conversa, instância, tenant, source ou purpose diferentes não compartilha a identidade lógica. O fingerprint existente inclui organização, conversa, instância, destino, source, purpose, tipo e conteúdo normalizado. A janela e as categorias elegíveis vêm de `config/message_governor.php`; humanos, transacionais, mídia/reply, high/critical, roteamento não configurado e retries da mesma intenção permanecem fora. O índice existente `conv_msg_dedup_lookup_idx` auxilia a busca; `conversations.id` fornece o lock. **Não foi criada migration, tabela ou constraint de produção.**

`OFF` segue sem supressão; `SHADOW` simula e envia. Fingerprints observados em shadow continuam úteis para a simulação entre mensagens shadow, mas a consulta efetiva exclui essas observações. Uma transição SHADOW → ENFORCE não transforma shadow anterior em reserva. A decisão é reavaliada sob lock, portanto a troca para OFF enquanto dois workers estão pausados permite os dois envios. Flags e escopos da G0.2-A continuam obrigatórios; não há ativação implícita.

## Falhas e reconciliação

- Timeout/deadlock/falha ao adquirir lock: exceção e evento de diagnóstico, **sem** chamada ao provider. A intenção permanece `pending` se a transação reverte; o evento durável pode exigir replay operacional explícito. Não há fail-open nesse trecho atômico.
- Crash após o commit do claim, antes ou durante o adapter: mensagem permanece `sending`. Não se pode afirmar automaticamente se houve aceitação externa. Mesmo ID não é reenviado; nova intenção equivalente dentro da janela é suprimida.
- Resultado externo desconhecido: `delivery_uncertain` e `requires_reconciliation` existentes permanecem. Não liberar reserva nem reenviar às cegas.
- Falha ao persistir um resultado que o provider fake aceitou: `sending` permanece e um novo intento equivalente é suprimido dentro da janela; o envio exige reconciliação pelo ID da mensagem, horário, logs e status do provider.
- Falha definitiva/transiente comprovadamente segura e retry da **mesma intenção** conservam o fluxo anterior; o retry é isento da deduplicação de novas intenções e mantém seu claim por ID.
- Janela expirada: a política antiga deixa de considerar a mensagem anterior. Isso **não** equivale a declarar seguro um `sending`/`delivery_uncertain`; nunca fazer retry cego do mesmo ID. Uma nova intenção após a janela é uma ação de negócio distinta e ainda requer avaliação operacional se a anterior estiver incerta.

O caminho atômico recusa dispatch em transação MySQL já aberta pelo chamador: permitir a chamada externa antes do commit dessa transação quebraria a garantia. O chamador deve persistir a intenção e despachar após commit. O teste cobre recusa e posterior retry seguro.

Consulta diagnóstica somente leitura, sempre filtrada por tenant:

```sql
SELECT id, conversation_id, whatsapp_instance_id, status, governor_reason_code,
       deduplication_fingerprint, send_attempts, last_send_attempt_at,
       JSON_EXTRACT(payload, '$.delivery_uncertain') AS delivery_uncertain,
       JSON_EXTRACT(payload, '$.requires_reconciliation') AS requires_reconciliation
FROM conversation_messages
WHERE organization_id = :organization_id
  AND direction = 'outbound'
  AND status = 'sending'
ORDER BY last_send_attempt_at ASC
LIMIT 100;
```

Logs de lock/erro e decisões incluem IDs, modo, motivo e tempo de espera, não conteúdo. O log de lock adquirido é `debug`; produção deve correlacionar `outbound_message.claim_acquired`, `message_governor.duplicate_prevented`, `message_governor.shadow_decision` e `message_governor.dedup_atomic_failed`. Ausência de log de provider não prova ausência de envio.

## Evidência e custo controlado

O teste opt-in `MessageGovernorAtomicMySqlTest` só roda com `GOVERNOR_MYSQL_CONCURRENCY=1` e conexão ao banco descartável `felitalk_g02b`. Ele usa dois processos, conexões independentes, barreira determinística e probe do provider fake. Cobriu corrida original/atual, conversas distintas, mudança de modo durante processamento, crash na entrada do adapter, lock timeout, recusa de transação externa e falha pós-provider na persistência. Os testes SQLite cobrem categorias legítimas, tenant/instância, OFF/SHADOW/ENFORCE, retry, janela e resultado incerto. Não houve chamada real à Meta ou Evolution.

Medição local MySQL 8.4.3, PHP 8.3, 20 amostras por grupo, sem rede/provider real, sem carga de produção:

| Grupo | p50 | p95 | consultas p50 |
| --- | ---: | ---: | ---: |
| Resolver G0.2-A isolado | 1,49 ms | 1,65 ms | 3 |
| Caminho sequencial anterior, sem colisão | 27,31 ms | 30,64 ms | 36 |
| Caminho atômico, sem colisão | 31,01 ms | 41,07 ms | 47 |
| Caminho atômico, com colisão | 9,26 ms | 11,70 ms | 13 |
| Caminho atômico, conversas distintas | 31,99 ms | 41,33 ms | 47 |

O incremento observado sem colisão foi cerca de 3,7 ms e 11 consultas na mediana desta amostra; em execuções anteriores variou, portanto não é meta de produção. O tempo dos processos concorrentes inclui a barreira artificial e não é uma medida direta de latência de produção. Na homologação, medir p50/p95/p99, taxa de colisão, espera por lock, fila e custo de consultas sob carga real antes de fixar metas. A G0.2-A continua lendo configuração a cada decisão; este trabalho não alterou seu cache.

O índice de fingerprint já existe, mas um `EXPLAIN` na pequena base descartável escolheu outro índice por estatística local. Isso não prova o plano de execução sob alto volume. Antes de ativar, verificar `EXPLAIN ANALYZE` e tempo de lock numa cópia representativa; só então decidir se é necessário índice adicional e migration própria.

## Implantação e limites

Não há migration nem rollback de schema. Em incidente, desligar primeiro a política/tenant/instância/global pelo controle G0.2-A; não modificar registros `sending` ou `delivery_uncertain` sem reconciliação. Rollback de código segue o release versionado, não FTP na árvore ativa. Ainda faltam homologação de alto volume, smoke de providers com números de teste, observabilidade operacional e as salvaguardas das próximas subfases. G0.2-B local não autoriza go-live.
