# FeliTalk Agendamentos 1.9.4.3 — shadow paralelo

O candidato `FeliTalk_Agendamentos_Candidate_1.9.4.3_Shadow.json` corrige o bloqueio que impedia a validação paralela enquanto o motor de atendimento atual continuava ativo.

SHA-256: `4AB1DA7BE0983ABC67175B95D744A7BA9809D9B892F8AFCF345AD8036B438E1A`.

## Decisões separadas

O contrato de contexto agora expõe duas autorizações independentes:

- `automation_allowed`: permite ao motor operacional responder e executar mutações;
- `shadow_interpretation_allowed`: permite somente interpretar a mensagem e validar o contrato estruturado.

O modo shadow pode ser autorizado sem trocar o motor ativo da organização para `n8n_v2`. Ele continua sem enviar mensagens, criar ou alterar reservas e sem persistir contexto operacional.

## Bloqueios preservados

A interpretação shadow permanece bloqueada quando houver:

- canal inativo ou pertencente a outro tenant;
- conversa atribuída a atendente humano;
- handoff humano ativo;
- organização sem autorização comercial;
- aplicação de integração inativa, expirada, sem `messages:send` ou de outro tenant;
- ausência dos entitlements `attendance`, `scheduling.enabled` ou `automation`.

## Ordem de implantação controlada

1. Publicar primeiro o backend FeliTalk com os novos campos de contexto e a política shadow.
2. Importar o JSON como workflow novo e inativo.
3. Reassociar as quatro credenciais já referenciadas: `Crypto`, `Future Context API`, `AI Context Interpreter` e `Future Structured API`.
4. Publicar o webhook isolado somente para homologação da organização 6.
5. Habilitar `enable_backend_context`, `enable_ai_shadow` e `enable_structured_backend` no nó `Configuration`.
6. Manter o workflow operacional atual como responsável pelas respostas ao cliente.

Importar ou ativar o workflow antes do backend atualizado fará o nó `Validate Context` interromper a execução por contrato incompatível, sem chamada operacional.

## Resultado esperado

Com a organização ainda no motor atual, a execução deve retornar `status: shadow_validated`, `processed: false` e `delivery_confirmed: false`. O menu atual pode continuar aparecendo ao cliente; o candidato shadow não envia uma segunda mensagem.

Se houver atendimento humano ou outro bloqueio de segurança, o resultado continua `shadow_only` com o motivo estruturado correspondente.
