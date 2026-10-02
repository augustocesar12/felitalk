<?php

namespace App\Services\Customers;

use App\Models\Contact;
use App\Models\CustomerCompany;
use App\Models\User;
use Illuminate\Support\Collection;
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

    /**
     * Sincroniza somente as empresas que o usuario pode administrar, preservando
     * vinculos fora do seu escopo de visibilidade.
     *
     * @param  Collection<int, CustomerCompany>  $availableCompanies
     * @param  array<int, int|string>  $selectedIds
     */
    public function syncForContact(Contact $contact, Collection $availableCompanies, array $selectedIds, User $actor): void
    {
        $availableCompanies = $availableCompanies
            ->filter(fn (CustomerCompany $company) => (int) $company->organization_id === (int) $contact->organization_id)
            ->keyBy('id');
        $selectedIds = collect($selectedIds)->map(fn ($id) => (int) $id)->filter()->unique();
        $existingIds = $contact->customerCompanies()
            ->whereIn('customer_companies.id', $availableCompanies->keys())
            ->pluck('customer_companies.id')
            ->map(fn ($id) => (int) $id);

        DB::transaction(function () use ($actor, $availableCompanies, $contact, $existingIds, $selectedIds): void {
            foreach ($selectedIds->diff($existingIds) as $companyId) {
                $this->link($availableCompanies->get($companyId), $contact, [], $actor);
            }

            foreach ($existingIds->diff($selectedIds) as $companyId) {
                $company = $availableCompanies->get($companyId);
                $before = $company->contacts()->whereKey($contact->id)->first()?->pivot;
                $company->contacts()->detach($contact->id);
                $this->audit->record($company, 'customer_company.contact_unlinked', $actor, [
                    'contact_id' => $contact->id,
                    'role' => $before?->role,
                    'position' => $before?->position,
                    'is_primary' => (bool) ($before?->is_primary ?? false),
                ]);
            }
        });
    }
}
