# FeliMeet API boundary (draft)

Status: contract preparation only. No user-facing integration is enabled in FeliTalk.

`MeetingProvider` is the only application boundary. `FeliMeetApiAdapter` is disabled by default and keeps `client_secret` exclusively in backend configuration. Authentication is provisionally represented by client credentials and must be aligned with the final FeliMeet API before enablement.

Expected endpoints, subject to confirmation:

- `POST /api/v1/meetings`
- `GET /api/v1/meetings/{id}`
- `POST /api/v1/meetings/{id}/invitations`
- `POST /api/v1/meetings/{id}/end`

Expected webhook events:

- `meeting.created`
- `meeting.started`
- `participant.joined`
- `participant.left`
- `meeting.ended`
- `meeting.failed`

The adapter uses short connection/request timeouts and translates connection, authorization, rate-limit, server and invalid-payload failures into a provider exception. A future application service must treat that exception as a degraded optional feature and must never block messaging.

The frozen `video_rooms`, `video_participants`, `video_sessions` and `video_invites` tables are not used by this boundary. No LiveKit or TURN domain exists in FeliTalk.
