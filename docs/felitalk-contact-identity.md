# Contact identity migration

`Contact` is the only core external-party entity. `ContactIdentity` supports `whatsapp`, `phone`, `email` and `external`, with normalized lookup scoped by organization/provider instance. `ExternalReference` links any core entity to an uninterpreted external system resource.

Migration strategy is add → backfill → dual-read → dual-write → validate → future cutover. `contacts.phone` and `contacts.email` remain for compatibility. The observer writes identities after contact saves; identity updates write the legacy field. Anonymization removes identities. No old column is dropped in phase 1.5.

Tenant checks occur before all identity mutations, and uniqueness prevents one provider identity from being claimed across contacts inside a tenant.

