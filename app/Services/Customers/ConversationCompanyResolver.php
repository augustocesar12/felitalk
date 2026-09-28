<?php

namespace App\Services\Customers;

use App\Models\AuditTrail;
use App\Models\Conversation;
use App\Models\CustomerCompany;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConversationCompanyResolver
{
    public function resolve(
        Conversation $conversation,
        ?string $content = null,
        ?CustomerCompany $explicitCompany = null,
        ?User $actor = null,
        string $explicitSource = 'manual',
    ): ?CustomerCompany {
        $conversation->loadMissing('contact.customerCompanies');

        if ($explicitCompany) {
            $this->assertValidRelation($conversation, $explicitCompany);

            return $this->assign($conversation, $explicitCompany, $explicitSource, 'confirmed', $actor);
        }

        if ($conversation->customer_company_id) {
            return CustomerCompany::query()
                ->where('organization_id', $conversation->organization_id)
                ->find($conversation->customer_company_id);
        }

        if (! $conversation->contact) {
            $this->markUnresolved($conversation);

            return null;
        }

        $companies = $conversation->contact->customerCompanies
            ->where('organization_id', $conversation->organization_id)
            ->where('status', CustomerCompany::STATUS_ACTIVE)
            ->values();

        $taxIds = $this->explicitTaxIds((string) $content);
        if ($taxIds !== []) {
            $matches = $companies->whereIn('tax_id_normalized', $taxIds)->values();
            if ($matches->count() === 1) {
                return $this->assign($conversation, $matches->first(), 'explicit_tax_id', 'resolved', $actor);
            }
        }

        if ($companies->count() === 1) {
            return $this->assign($conversation, $companies->first(), 'single_company_relation', 'resolved', $actor);
        }

        $this->markUnresolved($conversation);

        return null;
    }

    public function changeContext(Conversation $conversation, ?CustomerCompany $company, User $actor): ?CustomerCompany
    {
        if ($company) {
            return $this->resolve($conversation, explicitCompany: $company, actor: $actor);
        }

        $before = $conversation->customer_company_id;
        $metadata = $conversation->metadata ?? [];
        if ($before === null
            && ($metadata['company_resolution']['status'] ?? null) === 'unresolved'
            && ($metadata['company_resolution']['source'] ?? null) === 'manual') {
            return null;
        }
        $metadata['company_resolution'] = [
            'status' => 'unresolved',
            'source' => 'manual',
            'resolved_at' => now()->toISOString(),
        ];
        $conversation->forceFill(['customer_company_id' => null, 'metadata' => $metadata])->save();
        $this->recordConversationAudit($conversation, $actor, $before, null, 'manual');

        return null;
    }

    private function assign(Conversation $conversation, CustomerCompany $company, string $source, string $status, ?User $actor): CustomerCompany
    {
        if ((int) $conversation->customer_company_id === (int) $company->id) {
            return $company;
        }

        $before = $conversation->customer_company_id;
        DB::transaction(function () use ($conversation, $company, $source, $status, $actor, $before): void {
            $metadata = $conversation->metadata ?? [];
            $metadata['company_resolution'] = [
                'status' => $status,
                'source' => $source,
                'resolved_at' => now()->toISOString(),
            ];
            $conversation->forceFill(['customer_company_id' => $company->id, 'metadata' => $metadata])->save();
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'user_id' => $actor?->id,
                'event_type' => 'conversation.company_context_changed',
                'description' => 'Contexto empresarial do atendimento atualizado.',
                'metadata' => ['from_customer_company_id' => $before, 'to_customer_company_id' => $company->id, 'source' => $source],
            ]);
            $this->recordConversationAudit($conversation, $actor, $before, $company->id, $source);
        });

        return $company;
    }

    private function assertValidRelation(Conversation $conversation, CustomerCompany $company): void
    {
        $valid = (int) $company->organization_id === (int) $conversation->organization_id
            && $conversation->contact_id !== null
            && $company->contacts()
                ->where('contacts.organization_id', $conversation->organization_id)
                ->where('contacts.id', $conversation->contact_id)
                ->exists();

        if (! $valid) {
            throw ValidationException::withMessages([
                'customer_company_id' => 'A empresa deve pertencer ao tenant e estar vinculada ao contato da conversa.',
            ]);
        }
    }

    private function markUnresolved(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        if (($metadata['company_resolution']['status'] ?? null) === 'unresolved') {
            return;
        }
        $metadata['company_resolution'] = ['status' => 'unresolved', 'source' => 'system', 'resolved_at' => now()->toISOString()];
        $conversation->forceFill(['metadata' => $metadata])->save();
    }

    private function recordConversationAudit(Conversation $conversation, ?User $actor, mixed $before, mixed $after, string $source): void
    {
        AuditTrail::query()->create([
            'organization_id' => $conversation->organization_id,
            'actor_id' => $actor?->id,
            'action' => 'conversation.company_context_changed',
            'entity_type' => Conversation::class,
            'entity_id' => $conversation->id,
            'before' => ['customer_company_id' => $before],
            'after' => ['customer_company_id' => $after, 'source' => $source],
            'source' => $actor ? 'panel' : 'system',
            'occurred_at' => now(),
        ]);
    }

    /** @return array<int, string> */
    private function explicitTaxIds(string $content): array
    {
        preg_match_all('/(?:\b(?:cnpj|cpf|tax\s*id)\s*[:#-]?\s*)?(?:\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}|\d{3}\.\d{3}\.\d{3}-\d{2}|\b\d{14}\b)/iu', $content, $matches);

        return collect($matches[0] ?? [])
            ->map(fn (string $value) => CustomerCompany::normalizeTaxId(preg_replace('/^(?:cnpj|cpf|tax\s*id)\s*[:#-]?\s*/iu', '', $value)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
