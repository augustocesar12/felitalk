# Conversation domain

Canonical states are `new`, `waiting_agent`, `in_service`, `waiting_customer`, `waiting_internal`, `resolved`, `closed`. `LegacyConversationStatusMapper` dual-reads/writes the legacy status column while `canonical_status` is authoritative for new behavior.

Allowed transitions are exactly: new → waiting agent; waiting agent → in service; in service → waiting customer, waiting internal or resolved; either waiting state → in service; resolved → in service or closed. Reopening a closed conversation is the sole operator exception and is explicit/audited in `ConversationApplicationService`.

`ConversationApplicationService` exposes list, view, assign, transfer, status change, close and reopen use cases. Controllers can migrate one action at a time. `AssignmentService` provides manual, round-robin, least-loaded and fixed-agent strategies with locked writes and history. SLA timestamps and warning/breach/recovery events are generic.

Contexts and topics are tenant-owned, time-bounded records. Context types and topic names are text, never vertical enums. The generic timeline projects messages, assignment/transfer, status/audit, SLA, opportunity and automation records.

When an attendant assumes a WhatsApp conversation before the customer selects a department, the takeover clears the pending selection. Inbound events processed after the takeover skip automated flows, and pending department menu prompts are suppressed before dispatch. A later explicit close and reopen can start a new selection cycle.

