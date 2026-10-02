<?php

namespace App\Services\WhatsApp;

use App\Legacy\School\SchoolContactCompatibility;
use App\Models\Contact;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ContactCatalogService
{
    public function __construct(private readonly SchoolContactCompatibility $schoolCompatibility) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function save(Contact $contact, int $organizationId, array $validated): Contact
    {
        return DB::transaction(function () use ($contact, $organizationId, $validated) {
            $tagIds = $this->mergeTagIds(
                $organizationId,
                $validated['tag_ids'] ?? [],
                (string) ($validated['new_tags'] ?? '')
            );

            $metadata = $contact->metadata ?? [];
            $metadata['photo_url'] = filled($validated['photo_url'] ?? null)
                ? trim((string) $validated['photo_url'])
                : null;

            $contact->forceFill([
                'name' => trim((string) $validated['name']),
                'phone' => preg_replace('/\D+/', '', (string) $validated['phone']) ?: trim((string) $validated['phone']),
                'email' => $validated['email'] ?? null,
                'document' => $validated['document'] ?? null,
                'contact_type' => (string) $validated['contact_type'],
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'relationship' => $validated['relationship'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'metadata' => $metadata,
            ])->save();

            if (! ($validated['preserve_school_links'] ?? false)) {
                $this->schoolCompatibility->sync(
                    $contact,
                    $organizationId,
                    $validated['student_ids'] ?? [],
                    (string) ($validated['new_students'] ?? ''),
                    $validated['classroom_ids'] ?? [],
                    (string) ($validated['new_classrooms'] ?? '')
                );
            }
            $contact->tags()->sync($this->syncPayload($organizationId, $tagIds));

            $contact = $contact->fresh(['tags', 'customerCompanies']);

            return ($validated['preserve_school_links'] ?? false)
                ? $contact
                : $this->schoolCompatibility->hydrate($contact);
        });
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, array<string, int>>
     */
    private function syncPayload(int $organizationId, array $ids): array
    {
        return collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->mapWithKeys(fn (int $id) => [$id => ['organization_id' => $organizationId]])
            ->all();
    }

    /**
     * @param  array<int, int|string>  $selectedIds
     * @return array<int, int>
     */
    private function mergeTagIds(int $organizationId, array $selectedIds, string $newTags): array
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        foreach ($this->splitNames($newTags) as $name) {
            $slug = $this->resolveTagSlug($organizationId, $name);

            $tag = Tag::query()->firstOrCreate(
                [
                    'organization_id' => $organizationId,
                    'slug' => $slug,
                ],
                [
                    'name' => $name,
                    'color' => 'slate',
                    'is_active' => true,
                ]
            );

            if ($tag->name !== $name) {
                $tag->forceFill(['name' => $name])->save();
            }

            $ids->push($tag->id);
        }

        return $ids->unique()->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function splitNames(string $value): array
    {
        return collect(preg_split('/[\r\n,;]+/', $value) ?: [])
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function resolveTagSlug(int $organizationId, string $name): string
    {
        $baseSlug = Str::slug($name);
        $baseSlug = $baseSlug !== '' ? $baseSlug : 'tag';

        $existing = Tag::query()
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($name, $baseSlug) {
                $query->where('name', $name)
                    ->orWhere('slug', $baseSlug);
            })
            ->first();

        if ($existing) {
            return $existing->slug;
        }

        $slug = $baseSlug;
        $suffix = 2;

        while (Tag::query()
            ->where('organization_id', $organizationId)
            ->where('slug', $slug)
            ->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
