# Agenda Integrada no FeliTalk

A Agenda Integrada é uma experiência contextual da conversa. O FeliTalk não calcula disponibilidade nem replica appointments: o ERPRO é a fonte de verdade. O vínculo usa a tabela genérica `external_references` com `entity_type=App\\Models\\Contact`, `system=erpro` e `resource_type=customer`.

## Configuração

Configure `ERPRO_SCHEDULING_URL` (ou reutilize `ERPRO_LICENSING_URL`), `ERPRO_SAAS_CLIENT_ID` e `ERPRO_SAAS_CLIENT_SECRET`. A organização precisa ter `licensing_external_id`, licença local sincronizada e entitlement `scheduling.enabled=true`. O backend valida o entitlement antes de qualquer chamada; a UI só é renderizada para usuário ativo, não viewer, com acesso à conversa e contato válido.

## Fluxo

O botão **Agendar** e o card **Agenda** abrem um drawer. Sem vínculo, o atendente pesquisa por nome/telefone/e-mail, escolhe explicitamente entre múltiplos resultados ou confirma a criação do Customer. Depois seleciona serviço, profissional, data e um slot retornado pelo ERPRO, revisa e cria com UUID de idempotência. O sucesso atualiza o card e grava `appointment.created` na timeline, nunca como mensagem comum.

**Enviar confirmação** apenas preenche o composer. O envio continua sendo uma ação humana pelo endpoint normal de mensagens e, portanto, passa por `ConversationMessage`, `OutboundMessageSender`, provider, auditoria e regras vigentes de WhatsApp. **Abrir agenda completa** solicita um ticket SSO no backend e abre o ERPRO em nova aba.

## Falhas

O drawer trata ausência de cliente/serviço/profissional/slot, validação, 403, timeout/indisponibilidade e 409 de concorrência. Em conflito ele recarrega a disponibilidade. Segredos nunca chegam ao navegador e logs usam organization/request ID sem tokens.

## Smoke e rollback

Use o roteiro consolidado em `docs/felitalk-scheduling-integration.md` do ERPRO. Para rollback, desabilite `scheduling.enabled` e reverta o código; `external_references` já existia e deve ser preservada. Não há migration nova no FeliTalk.
