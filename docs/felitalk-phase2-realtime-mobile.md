# FeliTalk Phase 2 — realtime and mobile

## Static diagnosis baseline

The previous client disabled reconciliation whenever the socket reported `connected`. A dropped application event could therefore remain invisible indefinitely. When disconnected, the conversation fallback was 30 seconds and the inbox fallback was 60 seconds. Inbox event handling attempted a full HTML refresh, and its target containers were no longer present in the current workspace markup. The message history query loaded every visible message.

Production latency numbers must not be invented from local tests. The new telemetry starts an evidence window and `php artisan realtime:latency-report --hours=24` reports sample count plus p50, p95 and p99 for each available segment.

## Delivery design

1. A webhook receives or creates a correlation ID.
2. Message payload captures provider, webhook and persistence timestamps.
3. `ConversationChangeRecorder` appends a tenant-scoped monotonic cursor after commit.
4. `ConversationChanged` broadcasts only identifiers, cursor and timestamps on private channels through the dedicated `realtime` queue.
5. The browser immediately fetches authorized state and reports receive/render timestamps.
6. Reconciliation continues every 10 seconds while the socket is healthy and every 3 seconds while degraded.
7. Reconnect, visibility return and the browser `online` event trigger immediate reconciliation.

The database remains the source of truth. `conversation_changes` is a bounded change feed, not a persisted operational Queue entity. A retention command should be added after the production measurement window establishes the appropriate retention period.

## Inbox behavior

`GET /conversations/sync?cursor=<id>` returns only changed conversations visible to the authenticated tenant/user and honors the current search, department and queue filter. Cards are replaced individually, sorted by latest activity and briefly highlighted. Unread and the document title are updated without a full page reload.

## Conversation behavior

The initial message window is limited to 50 records. Older history uses `before_id` cursor pagination and preserves scroll position. A live message auto-scrolls only while the operator is already near the bottom; otherwise a “new messages” control appears.

## Mobile behavior

- Inbox is the full-screen starting view.
- Selecting an item opens a full-screen conversation with a back action.
- Context is a secondary full-screen drawer.
- Composer uses safe-area insets and 44px touch targets.
- Message/list feedback respects `prefers-reduced-motion`.
- No infrastructure-specific error is shown to the operator.

## Distributed manual test

Run only after explicit authorization for the target environment:

- four or more authenticated clients on different networks/cities;
- inbound and outbound messages;
- assignment, concurrent claim, transfer and status update;
- Wi-Fi to mobile network and mobile network to Wi-Fi;
- VPN on/off, suspend/resume, background/foreground and phone lock/unlock;
- Reverb stopped temporarily while messages arrive, then restored;
- two tabs for the same operator;
- verify no reload is needed and compare perceived response with the legacy jQuery/AJAX baseline.

Record correlation IDs and export `realtime:latency-report` before and after each scenario.
