# Conversation Workspace V1 — technical preparation

This document fixes the integration boundary for the new FeliTalk workspace. It is preparation, not a claim that the responsive redesign is implemented.

## Stable route and compatibility boundary

- Keep `/conversations` and `/conversations/{conversation}` as the public routes during the migration.
- Keep the current Blade workspace available as the rollback path.
- New UI components consume application-level read models; they must not query `Student`, `Classroom`, `Inventory` or `EventTable` directly.
- Mutations continue through authorized HTTP use cases and must carry the active `TenantContext`.

## Desktop composition

```text
WorkspaceHeader
├── ConversationListPanel
├── ConversationChatPanel
└── ConversationContextPanel
    ├── ContactCard
    ├── ServiceCard
    ├── OpportunityCard
    ├── UnifiedTimeline
    └── CopilotPanel
```

The initial server read model should expose only canonical fields: conversation identity/status/priority, assignment, contact summary, last message, unread count, SLA timestamps, current opportunity summary and timeline entries. Provider payloads and legacy school models stay behind adapters.

## Responsive behavior

- Desktop (`>= 1200px`): three simultaneous columns; resizable list/context panels may be added later without changing the read model.
- Tablet (`768px–1199px`): list or chat as the primary pane; context opens as a drawer.
- Mobile (`< 768px`): single primary pane; list, chat and context use explicit navigation and preserve draft/scroll state.
- Keyboard focus, unread state and reconnect state must remain visible without relying on color alone.

## Incremental slices

1. Extract `ListConversations` and `ViewConversation` read models behind the existing Blade views.
2. Extract assignment, transfer, status and send-message use cases without changing routes.
3. Introduce canonical status mapping and unified timeline projection.
4. Replace panels one at a time behind a tenant-scoped feature flag.
5. Validate desktop/tablet/mobile, Reverb reconnect and degraded polling before cutover.

## Gate to implementation

Before enabling a replacement panel for a tenant, require authorization and anti-IDOR coverage, loading/error/empty states, keyboard and responsive checks, event/realtime reconciliation, performance measurements with representative message volume, and a feature-flag rollback.
