<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Organization;

class ContactService
{
    public function findOrCreateFromWhatsapp(Organization $organization, array $data): Contact
    {
        $photoUrl = filled($data['photo_url'] ?? null)
            ? trim((string) $data['photo_url'])
            : null;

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
