# FeliTalk core boundaries

The dependency direction is `external/vertical system → compatibility boundary → generic IDs/DTOs/events → FeliTalk core`. The reverse direction is forbidden.

Core owns organizations, users/agents, departments, contacts and identities, conversations, contexts/topics, assignments, SLA, timeline, opportunities, automation and integrations. It does not interpret an external reference's `system`, `resource_type` or `external_id`.

Legacy school, event sales and inventory remain deployable modules but are frozen. They may hydrate old UI view data and map their records to generic contact IDs. No new relation, foreign key, service import or metadata field from a vertical may enter the core.

Feature ownership is divided into core features, vertical features and external integrations. `FeatureManager` resolves entitlements by stable feature key; plan names are translation input, not domain logic.

