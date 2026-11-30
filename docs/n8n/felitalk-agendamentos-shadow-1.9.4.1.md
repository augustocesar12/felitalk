# FeliTalk Agendamentos 1.9.4.1 — shadow

O candidato `FeliTalk_Agendamentos_Candidate_1.9.4.1_Shadow.json` preserva o caminho isolado da versão 1.9.4 e corrige o gate da IA: `enable_ai_shadow`, `enable_backend_context` e `enable_structured_backend` ficam `false` por padrão.

SHA-256: `A373913A36678F27082F0FB571727AE7233EE7839E22B4C91E4996BB49ADCAF8`.

O export observado na instância em 30/11/2026 estava inativo, porém tinha `enable_ai_shadow:true`. Por isso, a execução manual sintética 309 percorreu o nó de IA. O candidato 1.9.4.1 exige ativação consciente de cada gate.

Após a execução sintética 311, o parser foi endurecido para não combinar data, período e horário pertencentes a alternativas diferentes. No fixture complexo, as preferências temporais permanecem nulas e exigem esclarecimento; a preferência por “Mari ele” é classificada como flexível porque o cliente aceita outra pessoa. Intenções determinísticas fortes também não podem ser substituídas pela classificação candidata da IA.

## Contratos backend

- `GET /api/v1/integrations/guided-scheduling/conversations/{conversation}/context`
- `POST /api/v1/integrations/guided-scheduling/interpretations`

Ambos usam a credencial de integração existente, isolam o tenant e não expõem dados sensíveis. O POST é deliberadamente shadow: valida schema, evento, mensagem, versão, idempotência, política de automação e registra somente metadados seguros. Ele não envia mensagem, não cria reserva e não altera o contexto.

## Sequência de homologação

1. Implantar os contratos FeliTalk e confirmar os testes.
2. Importar 1.9.4.1 como workflow novo e inativo.
3. Confirmar as quatro referências de credenciais.
4. Executar Manual Test com todos os gates `false`.
5. Ativar somente `enable_backend_context` e validar uma leitura da empresa 6.
6. Ativar `enable_structured_backend` ainda em shadow e validar `shadow_validated`.
7. Ativar IA somente em teste autorizado e acompanhar custo, latência e schema.
8. Não redirecionar o receptor de produção enquanto o modo shadow não tiver corpus aprovado.

O workflow 1.9.3 publicado permanece responsável pelo atendimento atual. Não há migration nesta etapa.

Validação local: 948 testes FeliTalk, 942 aprovados, 6 ignorados e 5.543 assertions; 13 testes focados do atendimento guiado, 113 assertions; validator estrutural do n8n aprovado.
