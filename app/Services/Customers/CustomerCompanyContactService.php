<?php

namespace App\Services\Customers;

use App\Models\Contact;
use App\Models\CustomerCompany;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerCompanyContactService
{
    public function __construct(private readonly CustomerCompanyAudit $audit) {}

    public function link(CustomerCompany $company, Contact $contact, array $attributes, ?User $actor = null): void
    {
        if ((int) $company->organization_id !== (int) $contact->organization_id) {
            throw ValidationException::withMessages([
                'contact_id' => 'A empresa e o contato devem pertencer ao mesmo tenant.',
            ]);
        }

        $existing = $company->contacts()->whereKey($contact->id)->first()?->pivot;
        $after = [
            'organization_id' => $company->organization_id,
            'role' => filled($attributes['role'] ?? null) ? trim((string) $attributes['role']) : null,
            'position' => filled($attributes['position'] ?? null) ? trim((string) $attributes['position']) : null,
            'is_primary' => (bool) ($attributes['is_primary'] ?? false),
            'notes' => filled($attributes['notes'] ?? null) ? trim((string) $attributes['notes']) : null,
        ];

        DB::transaction(function () use ($after, $company, $contact): void {
            if ($after['is_primary']) {
                DB::table('customer_company_contact')->where('customer_company_id', $company->id)->update(['is_primary' => false]);
            }
            $company->contacts()->syncWithoutDetaching([$contact->id => $after]);
        });

        $this->audit->record(
            $company,
            $existing ? 'customer_company.contact_updated' : 'customer_company.contact_linked',
            $actor,
            $existing ? ['contact_id' => $contact->id, 'role' => $existing->role, 'position' => $existing->position, 'is_primary' => (bool) $existing->is_primary] : null,
            ['contact_id' => $contact->id, 'role' => $after['role'], 'position' => $after['position'], 'is_primary' => $after['is_primary']],
        );
    }
}
