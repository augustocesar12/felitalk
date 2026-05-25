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
                ], fn ($value) => $value !== null && $value !== ''),
            ]
        );

        $attributes = [];

        if (! $contact->name && ! empty($data['name'])) {
            $attributes['name'] = $data['name'];
        }

        if ($photoUrl) {
            $metadata = $contact->metadata ?? [];

            if (($metadata['photo_url'] ?? null) !== $photoUrl) {
                $metadata['photo_url'] = $photoUrl;
                $attributes['metadata'] = $metadata;
            }
        }

        if ($attributes !== []) {
            $contact->forceFill($attributes)->save();
        }

        return $contact;
    }
}
