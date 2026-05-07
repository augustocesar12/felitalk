<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Organization;

class ContactService
{
    public function findOrCreateFromWhatsapp(Organization $organization, array $data): Contact
    {
        $contact = Contact::query()->firstOrCreate(
            [
                'organization_id' => $organization->id,
                'phone' => $data['phone'],
            ],
            [
                'name' => $data['name'] ?: null,
                'contact_type' => 'unknown',
                'metadata' => [
                    'source' => 'whatsapp',
                ],
            ]
        );

        if (! $contact->name && ! empty($data['name'])) {
            $contact->forceFill(['name' => $data['name']])->save();
        }

        return $contact;
    }
}
