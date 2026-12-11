# Issue #85 — incremento 3: classificação contextual em observação

## Evidência operacional (11/12/2026)

98 mensagens sinalizadas em quatro conversas no piloto, não 98 loops
independentes. A revisão manual encontrou robôs interagindo entre si, uma
pessoa com dificuldade de escolher uma opção do menu e uma conversa legítima
que entrou em loop entre robôs após encerramento. Identificadores e conteúdo de
clientes foram omitidos. O padrão alternado continua sendo uma heurística.

## Entrega

O detector e os limites existentes permanecem intactos (3 pares/60s, pausa
900s somente quando a política já estiver em enforce). Nenhuma configuração
ou migration nova. Uma detecção existente passa a receber contexto consultivo:
alternating_sequence, invalid_department_menu ou recent_inbound_reopen. Os
dois sinais booleanos independentes preservam casos sobrepostos. Reabertura
recente usa o timestamp canônico interno, janela experimental de 120 segundos;
não prova que a mensagem de encerramento foi enviada nem que o contato é um
robô. Opção inválida usa intenção interna e estado vigente, não texto recebido.
Não altera decisão, não transfere, não suspende adicionais, não impede reabertura.

O contexto é persistido em payload.governor_anti_loop.context e incluído no
log shadow existente. Não registra corpo, telefone nem novos dados pessoais.
Dados antigos não são reclassificados. Sem inferir identidade do remetente.
A pesquisa por #ID usa igualdade exata na central e em excluídos; mantém
escopo, filtros e regras de visibilidade atuais. Busca por telefone/nome
permanece inalterada.

## Consulta após deploy autorizado

```sql
SELECT organization_id, whatsapp_instance_id, conversation_id,
       JSON_UNQUOTE(JSON_EXTRACT(payload, '$.governor_anti_loop.context.classification')) AS classification,
       COUNT(*) AS flagged_messages,
       MIN(governed_at) AS first_detection,
       MAX(governed_at) AS last_detection
FROM conversation_messages
WHERE deleted_at IS NULL AND direction = 'outbound'
  AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.governor_anti_loop.shadow')) = 'true'
  AND governed_at >= '2026-12-11 00:00:00'
GROUP BY organization_id, whatsapp_instance_id, conversation_id, classification
ORDER BY flagged_messages DESC;
```

Ajustar a data para o momento de deploy real. Classificação NULL indica
registro sem contexto novo. Reavaliar por conversa e por ciclo, não por total
de mensagens. Não ativar enforce sem revisão operacional.

## Próximos incrementos sujeitos a aceite

- Menu: contar tentativas inválidas por ciclo e inbound distinto, com
  idempotência/concorrência, instrução alternativa e handoff canônico para
  departamento autorizado. Preservar seleção válida, atendimento humano,
  expediente e configuração por escopo.
- Pós-encerramento: correlacionar fechamento, envio efetivamente confirmado
  e novo inbound; observar primeiro, sem atrasar solicitações legítimas.
- Enforce contextual: decisão revalidada pré-transporte, feature flag,
  notificações e liberação auditada; revisar situações inconclusivas.
- Interface: indicadores, filtro de detecção e liberação com permissões.

## Validação

Testes unitários de classificação, teste shadow com reabertura recente e
regressão de pesquisa #ID. Executar CI completo, Pint e homologação com
provedor fake; preservar os testes existentes de concorrência e isolamento.
Nenhum deploy, merge ou mudança de configuração é autorizado por este PR.
