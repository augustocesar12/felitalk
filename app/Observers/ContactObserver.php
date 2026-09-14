<?php

namespace App\Observers;

use App\Models\Contact;
use App\Services\Contacts\ContactIdentityService;
use App\Tenancy\TenantContext;

class ContactObserver
{
    public bool $afterCommit = true;

    public function saved(Contact $contact): void
    {
        app(TenantContext::class)->run((int) $contact->organization_id,
            fn () => app(ContactIdentityService::class)->syncLegacyFields($contact));
    }
}
