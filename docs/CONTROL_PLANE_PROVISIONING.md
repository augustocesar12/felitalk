# Provisionamento pelo ERPRO Control Plane

O ERPRO representa o estado desejado e o FeliTalk o estado real. O `ProvisioningService` reconcilia os dois sem substituir o licenciamento existente.

O ERPRO cria uma identidade única do FeliTalk, reutiliza a credencial service-to-service e gera webhook secret. `application.register` é salvo em outbox criptografada e entregue por queue após o commit. O payload é assinado com RSA-SHA256 pela chave privada exclusiva do ERPRO. O FeliTalk valida assinatura, timestamp, `event_id`, schema, UUID e slug com a chave pública antes de salvar secrets criptografados em `platform_registrations`.

Configuração mínima:

```text
ERPRO_LICENSING_URL=https://erpro.exemplo
ERPRO_APP_SLUG=felitalk
ERPRO_PROVISIONING_PUBLIC_KEY_PATH=/run/secrets/erpro-public.pem
```

Após o registro global, `tenant.provision` envia aplicação, cliente, licença, plano, entitlements e limits. O FeliTalk cria ou reconhece a organização pela referência estável do cliente, gera `licensing_external_id` e devolve esse identificador ao ERPRO. Repetições não duplicam organizações.

`provisioning_status` é independente de `licensing_status`. O receptor mantém `event_id` e hash: replay idêntico retorna o ACK anterior e conteúdo divergente retorna `REPLAY_MISMATCH`. Falhas transitórias usam backoff de 1, 5, 15, 30 e 60 minutos; falhas permanentes não entram em retry infinito.

Novos tenants precisam de aplicação registrada, tenant provisionado e licença ativa para iniciar o onboarding. Organizações existentes usam `legacy_provisioned`. O contrato dedicated, geração de `.env`, `installation_uuid`, `license_key` e endpoints existentes não foram alterados. ConstruApp permanece fora desta implementação.
