<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\ContactIdentity;
use App\Support\PhoneNumber;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ContactIdentityService
{
    public function __construct(private TenantContext $tenantContext) {}

    public function normalize(string $type, string $value): string
    {
        $value = trim($value);

        return match ($type) {
            'whatsapp', 'phone' => PhoneNumber::normalize($value) ?? '',
            'email' => Str::lower($value),
            'external' => $value,
            default => throw new InvalidArgumentException("Unsupported contact identity type [{$type}]."),
        };
    }

    public function upsert(
        Contact $contact,
        string $type,
        string $value,
        ?string $provider = null,
        ?string $providerInstanceId = null,
        array $metadata = [],
    ): ContactIdentity {
        $this->tenantContext->assertOrganization((int) $contact->organization_id);
        $normalized = $this->normalize($type, $value);

        if ($normalized === '') {
            throw new InvalidArgumentException('A contact identity value is required.');
        }

        $identity = ContactIdentity::query()->updateOrCreate([
            'organization_id' => $this->tenantContext->id(),
            'type' => $type,
            'provider' => $provider,
            'provider_instance_id' => $providerInstanceId,
            'normalized_value' => $normalized,
        ], [
            'contact_id' => $contact->id,
            'value' => trim($value),
            'metadata' => $metadata,
        ]);

        if (in_array($type, ['whatsapp', 'phone'], true) && $contact->phone !== $normalized) {
            $contact->forceFill(['phone' => $normalized])->save();
        }

        if ($type === 'email' && $contact->email !== Str::lower(trim($value))) {
            $contact->forceFill(['email' => Str::lower(trim($value))])->save();
        }

        return $identity;
    }

    public function syncLegacyFields(Contact $contact): void
    {
        if (filled($contact->phone)) {
            $this->upsert($contact, 'whatsapp', (string) $contact->phone, metadata: ['source' => 'legacy_dual_write']);
        }

        if (filled($contact->email)) {
            $this->upsert($contact, 'email', (string) $contact->email, metadata: ['source' => 'legacy_dual_write']);
        }
    }
}
