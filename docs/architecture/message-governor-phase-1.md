# Message Governor — Phase 1 boundaries

The canonical conversational outbound path is:

```text
producer
→ OutboundIntentService
→ conversation_messages
→ DomainEventBus (message.send_requested)
→ ProcessDomainEvent
→ OutboundDispatchService
→ MessageGovernor
→ OutboundMessageSender
→ MessagingProviderRegistry
→ provider adapter
```

The Phase 1 policy is pass-through. Disabling `MESSAGE_GOVERNOR_ENABLED` disables policy evaluation effects, not the canonical dispatch boundary; the recorded reason becomes `governor_disabled`.

## Explicit temporary exceptions

- `TransferNotificationService`: operational outbound to attendants which does not create a conversational `ConversationMessage`. Keep as an operational exception. TODO: model this class of traffic in a future dedicated `outbound_intents` design.
- `WhatsappInstanceController`: administrative channel test, outside ordinary conversational traffic.
- `OutboundMessageRetryService`: legacy retry transport retained until Phase 2. Its atomic claim/idempotency risk must be solved before it can safely converge.
- `EvolutionGoWebhookController`, `WhatsAppCloudApiWebhookController`, `IncomingMessageProcessor`, and `ConversationAttachmentService`: inbound/provider infrastructure, not conversational outbound producers.
- FeliMeet invitation: remains synchronous to preserve its API behavior, but now passes through `OutboundDispatchService` and the Governor before the sender.

## Deferred constraints

- The event lock remains `organization + conversation`; provider instance is not part of the key yet.
- `EVENT_ENGINE_ENABLED=false` remains supported through synchronous dispatch of the same domain event handler. Production should use the event engine as the canonical queued path.
- Historical `sent_at` semantics are inconsistent. Governor analytics must use delivery status and `governed_at`, never count `pending` as sent, and must not treat legacy `sent_at` as provider acceptance.
- No semantic deduplication, aggregation, suppression, rate control, circuit breaker, new generic outbox, or retry redesign is part of Phase 1.
