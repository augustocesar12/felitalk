# ADR: FeliMeet integration boundary

Status: accepted, 2026-09-14.

FeliMeet is a separate product and service. FeliTalk will integrate through a future `MeetingProvider` contract and `FeliMeetApiAdapter`. The only planned core persistence is a lightweight external meeting reference associated with a conversation.

The existing `video_rooms`, `video_participants`, `video_sessions` and `video_invites` tables were inspected: they are introduced by the Production V1 additive migration and currently have no runtime controller/service consumers. Their models and schema are frozen. No new feature, LiveKit domain, TURN configuration or participant lifecycle will be built on them in FeliTalk. They are not removed until data/installation usage is proven safe.

Consequences: FeliTalk owns authorization to request/show a meeting reference; FeliMeet owns rooms, sessions, media infrastructure and provider-specific state. Failures degrade the meeting affordance without blocking conversation delivery.
