<?php

namespace App\Services\WhatsApp;

use App\Models\Classroom;
use App\Models\Contact;
use App\Models\Student;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ContactCatalogService
{
    /**
     * @param  array<string, mixed>  $validated
     */
    public function save(Contact $contact, int $organizationId, array $validated): Contact
    {
        return DB::transaction(function () use ($contact, $organizationId, $validated) {
            $studentIds = $this->mergeStudentIds(
                $organizationId,
                $validated['student_ids'] ?? [],
                (string) ($validated['new_students'] ?? '')
            );
            $classroomIds = $this->mergeClassroomIds(
                $organizationId,
                $validated['classroom_ids'] ?? [],
                (string) ($validated['new_classrooms'] ?? '')
            );
            $tagIds = $this->mergeTagIds(
                $organizationId,
                $validated['tag_ids'] ?? [],
                (string) ($validated['new_tags'] ?? '')
            );

            $primaryStudentName = Student::query()
                ->whereIn('id', $studentIds)
                ->orderBy('name')
                ->value('name');
            $metadata = $contact->metadata ?? [];
            $metadata['photo_url'] = filled($validated['photo_url'] ?? null)
                ? trim((string) $validated['photo_url'])
                : null;

            $contact->forceFill([
                'name' => trim((string) $validated['name']),
                'phone' => preg_replace('/\D+/', '', (string) $validated['phone']) ?: trim((string) $validated['phone']),
                'email' => $validated['email'] ?: null,
                'document' => $validated['document'] ?: null,
                'contact_type' => (string) $validated['contact_type'],
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'student_name' => $primaryStudentName,
                'relationship' => $validated['relationship'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'metadata' => $metadata,
            ])->save();

            $contact->students()->sync($this->syncPayload($organizationId, $studentIds));
            $contact->classrooms()->sync($this->syncPayload($organizationId, $classroomIds));
            $contact->tags()->sync($this->syncPayload($organizationId, $tagIds));

            return $contact->fresh(['students', 'classrooms', 'tags']);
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
    private function mergeStudentIds(int $organizationId, array $selectedIds, string $newStudents): array
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        foreach ($this->splitNames($newStudents) as $name) {
            $student = Student::query()->firstOrCreate(
                [
                    'organization_id' => $organizationId,
                    'name' => $name,
                ],
                [
                    'contact_type' => 'student',
                    'relationship' => 'student',
                    'is_active' => true,
                ]
            );

            $ids->push($student->id);
        }

        return $ids->unique()->values()->all();
    }

    /**
     * @param  array<int, int|string>  $selectedIds
     * @return array<int, int>
     */
    private function mergeClassroomIds(int $organizationId, array $selectedIds, string $newClassrooms): array
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        foreach ($this->splitNames($newClassrooms) as $name) {
            $classroom = Classroom::query()->firstOrCreate(
                [
                    'organization_id' => $organizationId,
                    'name' => $name,
                ],
                [
                    'is_active' => true,
                ]
            );

            $ids->push($classroom->id);
        }

        return $ids->unique()->values()->all();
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
