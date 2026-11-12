# Message Governor — Phase 2

Phase 2 keeps `conversation_messages` plus `domain_events` as the existing durable path. It does not add a generic outbox or another provider dispatch path.

## 2A — outbound identity and atomic claim

- Every new outbound intent receives an `idempotency_key` owned by `OutboundIntentService`.
- Without an application key, the stable identity is `message:{id}`. Application keys are hashed before persistence.
- The database enforces uniqueness by organization, WhatsApp instance and key; historical rows may remain `null`.
- The sender exclusively owns the atomic `pending -> sending` claim and increments `send_attempts` in that same update.
- A rejected claim is a no-op and never calls a provider.

The integration command key remains independently validated by `integration_commands`. Its application-scoped value is deterministically related to the outbound key without conflating the two domains.

## 2B — retry and uncertain delivery

`OutboundRetryPolicy` separates outcomes into:

- `definitive_failure`: safe to keep failed; no automatic retry;
- `transient_retryable`: only an explicit provider/application classification may enter bounded retry;
- `delivery_uncertain`: timeout, 408, 429, 5xx, connection exception or another outcome that does not prove non-delivery.

A safe retry reuses the same message and key, increments `retry_count`, creates another durable `message.send_requested` event and returns through `OutboundIntent -> Dispatch -> Governor -> Sender`. Maximum attempts and backoff are configured in `config/message_governor.php`.

Uncertain delivery stays `sending`, records `delivery_uncertain` and `requires_reconciliation`, emits no automatic retry and blocks manual retry. The existing audited `messaging:reconcile` flow is the only path to confirm `delivered` or `not_sent`.

## 2C — deterministic duplicate suppression

The policy hashes a controlled canonical representation: tenant, conversation, instance/channel, destination, source, purpose, message type and text after trimming edges and normalizing line endings. Message content is never logged.

Default eligible scopes are deliberately narrow:

- bot: conversation, greeting, status and notification;
- automation: conversation, greeting, status and notification;
- system: greeting only.

Human, integration, AI, transactional, campaign, template, routing/transfer, reply, media, high/critical priority, explicit exemptions and retries are not suppressed. The windows are configured per source and purpose. A suppression records `governor_status=suppressed`, reason `duplicate_within_window`, policy version, fingerprint and a structured log, then stops before the provider.

## Operational boundary

The feature flag remains `MESSAGE_GOVERNOR_ENABLED`. Retry safety and atomic claims remain active regardless of duplicate-policy enablement. No production migration, deployment or provider smoke is part of this phase.
