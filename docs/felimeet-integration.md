# FeliMeet no FeliTalk

O FeliMeet permanece um serviço independente. O FeliTalk armazena apenas o estado da reunião, referências remotas e links de acesso. Não há implementação local de mídia, WebRTC, LiveKit, TURN ou Egress.

## Ativação

O módulo inicia desabilitado. São necessárias as duas permissões da organização e a configuração do ambiente:

- `FELIMEET_ENABLED=true` e `FELIMEET_BASE_URL`, `FELIMEET_CLIENT_ID`, `FELIMEET_CLIENT_SECRET` configurados no servidor;
- `settings["feature.felimeet.enabled"] = true` na organização;
- entitlement `felimeet` concedido pela licença ou por `settings.feature_entitlements.felimeet` no ambiente sem licença.

As credenciais ficam somente no backend. `FELIMEET_WEBHOOK_SECRET` deve ser um segredo próprio, distinto do client secret. O webhook aceita `X-FeliMeet-Timestamp` e `X-FeliMeet-Signature`, esta última calculada como HMAC SHA-256 sobre `<timestamp>.<corpo bruto>`. O evento precisa trazer `event_id`, `organization_id`, `external_reference=conversation:<id>`, `meeting_id`, `event` e `occurred_at`. A janela de tolerância é configurada por `FELIMEET_WEBHOOK_TOLERANCE` (300 segundos por padrão). O `event_id` é deduplicado por reunião.

## Contrato em validação

O adapter atual usa o esboço `/api/v1/meetings`, `/api/v1/meetings/{id}` e `/api/v1/meetings/{id}/end`, com autenticação HTTP Basic, cabeçalhos `Idempotency-Key` e `X-Correlation-ID`. A resposta de criação precisa fornecer `meeting_id` ou `id`, `status`, `host_url` e `guest_url` para envio imediato. A integração real depende de validar esses caminhos, autenticação, formato dos eventos e respostas contra a API efetiva do FeliMeet. Enquanto isso, mantenha `FELIMEET_ENABLED=false` fora dos testes.

O convite usa `ConversationMessage` e `OutboundMessageSender`, a mesma infraestrutura de mensagens do atendimento. Uma reunião sem `guest_url` pode ser criada, mas não envia convite até o link estar disponível. Eventos assinados atualizam a reunião, entram na timeline e são registrados no barramento de eventos para entrega a receptores como n8n.

## Rollback

Desative `FELIMEET_ENABLED` para bloquear criação e ações imediatamente. Reverta as mudanças do código se necessário. A migration `2026_09_16_000001_create_meetings_tables` pode ser revertida somente após exportar ou dispensar os registros das reuniões, pois seu rollback remove `meetings` e `meeting_webhook_receipts`.
