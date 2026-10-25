<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Organization;
use Illuminate\Database\UniqueConstraintViolationException;

class ContactService
{
    public function findOrCreateFromWhatsapp(Organization $organization, array $data): Contact
    {
        $photoUrl = filled($data['photo_url'] ?? null)
            ? trim((string) $data['photo_url'])
            : null;

        try {
            $contact = Contact::query()->firstOrCreate(
                [
                    'organization_id' => $organization->id,
                    'phone' => $data['phone'],
                ],
                [
                    'name' => $data['name'] ?: null,
                    'contact_type' => 'unknown',
                    'metadata' => array_filter([
                        'source' => 'whatsapp',
                        'photo_url' => $photoUrl,
                        'provider_jid' => filled($data['provider_jid'] ?? null) ? trim((string) $data['provider_jid']) : null,
                    ], fn ($value) => $value !== null && $value !== ''),
                ]
            );
        } catch (UniqueConstraintViolationException $exception) {
            // Another webhook may have committed this contact after our RR
            // snapshot. Laravel's plain fallback read cannot see it; use the
            // same unique tenant/phone identity with a current locking read.
            $contact = Contact::query()
                ->where('organization_id', $organization->id)
                ->where('phone', $data['phone'])
                ->lockForUpdate()
                ->first() ?? throw $exception;
        }

        $attributes = [];

        if (! $contact->name && ! empty($data['name'])) {
            $attributes['name'] = $data['name'];
        }

        $metadata = $contact->metadata ?? [];
        $metadataChanged = false;

        if ($photoUrl) {
            if (($metadata['photo_url'] ?? null) !== $photoUrl) {
                $metadata['photo_url'] = $photoUrl;
                $metadataChanged = true;
            }
        }

        $providerJid = filled($data['provider_jid'] ?? null) ? trim((string) $data['provider_jid']) : null;

        if ($providerJid && ($metadata['provider_jid'] ?? null) !== $providerJid) {
            $metadata['provider_jid'] = $providerJid;
            $metadataChanged = true;
        }

        if ($metadataChanged) {
            $attributes['metadata'] = $metadata;
        }

        if ($attributes !== []) {
            $contact->forceFill($attributes)->save();
        }

        return $contact;
    }
}
