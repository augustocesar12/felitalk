# FeliTalk Agendamentos 1.9.5 — ponte operacional controlada

O candidato `FeliTalk_Agendamentos_Candidate_1.9.5_Controlled_Bridge.json` promove o contrato shadow validado para uma primeira ponte operacional, sem substituir o domínio de agendamento do ERPRO e sem enviar diretamente ao provider.

SHA-256: `ED6BAEA160824D3ECC9A00ABD4F65BF980E65D5E5D8C38F25CC9C9D062AB3D92`.

## Comportamento

O fluxo continua executando, nesta ordem:

1. HMAC e janela anti-replay;
2. restrição à organização 6;
3. leitura do contexto autorizado;
4. interpretação determinística e IA opcional;
5. validação do contrato estruturado no FeliTalk;
6. gate operacional adicional;
7. delegação ao endpoint guiado existente;
8. criação de intenção outbound idempotente;
9. envio pelo Message Governor e adapters existentes.

O n8n não chama Meta ou Evolution diretamente.

## Gate operacional

`enable_operational_bridge` permanece `false` no JSON. Mesmo quando habilitado manualmente, a ponte exige simultaneamente:

- resultado estruturado `shadow_validated`;
- evento real, nunca fixture sintética;
- organização elegível igual a 6;
- contexto verificado;
- `automation_allowed=true` retornado pelo backend;
- flag operacional explicitamente habilitada.

Qualquer condição ausente mantém a saída shadow e não cria mensagem.

## Idempotência e incerteza

- `Idempotency-Key` usa o `event_id` recebido;
- o endpoint guiado rejeita chave divergente;
- o contexto impede processar novamente `message_id` já consumido;
- a intenção outbound usa chave determinística por conversa e mensagem;
- HTTP 408, 429, 5xx ou timeout não são tratados como entrega recusada: o resultado é `operational_unknown` e exige reconciliação;
- `delivery_confirmed` permanece `false` porque HTTP 200/202 do backend não comprova entrega no WhatsApp.

## Ativação controlada

1. Concluir o merge/deploy do backend que aceita `rules_and_ai`.
2. Importar este JSON como workflow novo e mantê-lo inativo.
3. Reassociar as referências existentes `Crypto`, `Future Context API`, `AI Context Interpreter` e `Future Structured API`. A ponte reutiliza o mesmo Bearer aprovado e não cria nova credencial.
4. Manter as quatro flags falsas e executar o Manual Test sintético.
5. Confirmar que existe apenas um receptor operacional para o evento.
6. Configurar a organização 6 para o motor externo tradicional temporário e confirmar `automation_allowed=true` no contexto.
7. Ativar primeiro IA, contexto e contrato estruturado; confirmar novamente `shadow_validated`.
8. Somente então habilitar `enable_operational_bridge=true` e testar com o número controlado.

Não habilitar a ponte enquanto o menu interno também estiver respondendo. O corte deve ser único para evitar duas intenções outbound para a mesma mensagem.

## Limite desta versão

A ponte reutiliza o motor guiado existente e seu fluxo completo de catálogo, profissional, data, horário e confirmação. A interpretação V2 permanece registrada para comparação, mas ainda não substitui cada decisão do motor tradicional. A migração dessas decisões deve ocorrer incrementalmente, preservando confirmações e mutações no backend.
