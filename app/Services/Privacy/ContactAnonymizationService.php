<?php

namespace App\Services\Privacy;

use App\Legacy\School\SchoolContactCompatibility;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ContactAnonymizationService
{
    public function __construct(private readonly SchoolContactCompatibility $schoolCompatibility) {}

    public function anonymize(Contact $contact, ?User $actor = null, ?string $reason = null): Contact
    {
        return DB::transaction(function () use ($contact, $actor, $reason) {
            $contact->loadMissing('tags');

            $metadata = $contact->metadata ?? [];
            $metadata['anonymized_at'] = now()->toIso8601String();
            $metadata['anonymized_by'] = $actor?->id;
            $metadata['anonymization_reason'] = $reason ?: 'Solicitação LGPD';
            $metadata['previous_contact_type'] = $contact->contact_type;

            $contact->forceFill([
                'name' => 'Titular anonimizado',
                'phone' => sprintf('anon-%d-%s', $contact->id, now()->format('YmdHis')),
                'email' => null,
                'document' => null,
                'contact_type' => 'unknown',
                'student_name' => null,
                'relationship' => null,
                'notes' => null,
                'is_active' => false,
                'metadata' => $metadata,
            ])->saveQuietly();

            $this->schoolCompatibility->detach($contact);
            $contact->tags()->detach();
            $contact->identities()->delete();

            return $contact->refresh();
        });
    }

    /**
     * @return Collection<int, Contact>
     */
    public function eligibleForRetention(int $organizationId, int $days): Collection
    {
        $cutoff = now()->subDays($days);

        return Contact::query()
            ->with('conversations:id,contact_id,status,closed_at')
            ->where('organization_id', $organizationId)
            ->whereHas('conversations')
            ->get()
            ->filter(function (Contact $contact) use ($cutoff) {
                $conversations = $contact->conversations;

                if ($conversations->isEmpty()) {
                    return false;
                }

                if ($conversations->contains(fn ($conversation) => $conversation->status !== 'closed')) {
                    return false;
                }

                $latestClosedAt = $conversations->max('closed_at');

                return $latestClosedAt !== null
                    && $latestClosedAt->lessThanOrEqualTo($cutoff)
                    && blank($contact->metadata['anonymized_at'] ?? null);
            })
            ->values();
    }
}
