<?php

namespace App\Legacy\School;

use App\Models\Classroom;
use App\Models\Contact;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Compatibility boundary for installations that still use the frozen school module.
 *
 * Nothing in the FeliTalk domain or application core may depend on this class.
 */
class SchoolContactCompatibility
{
    public function hydrate(Contact $contact): Contact
    {
        if (! $contact->exists) {
            return $contact
                ->setRelation('students', collect())
                ->setRelation('classrooms', collect());
        }

        $studentIds = DB::table('contact_student')
            ->where('organization_id', $contact->organization_id)
            ->where('contact_id', $contact->id)
            ->pluck('student_id');
        $classroomIds = DB::table('classroom_contact')
            ->where('organization_id', $contact->organization_id)
            ->where('contact_id', $contact->id)
            ->pluck('classroom_id');

        return $contact
            ->setRelation('students', Student::query()->where('organization_id', $contact->organization_id)->whereIn('id', $studentIds)->orderBy('name')->get())
            ->setRelation('classrooms', Classroom::query()->where('organization_id', $contact->organization_id)->whereIn('id', $classroomIds)->orderBy('name')->get());
    }

    /** @param Collection<int, Contact> $contacts */
    public function hydrateMany(Collection $contacts): Collection
    {
        return $contacts->each(fn (Contact $contact) => $this->hydrate($contact));
    }

    /** @return array{students: Collection, classrooms: Collection} */
    public function options(int $organizationId): array
    {
        return [
            'students' => Student::query()->where('organization_id', $organizationId)->where('is_active', true)->orderBy('name')->get(),
            'classrooms' => Classroom::query()->where('organization_id', $organizationId)->where('is_active', true)->orderBy('name')->get(),
        ];
    }

    /**
     * @param  array<int, int|string>  $selectedStudentIds
     * @param  array<int, int|string>  $selectedClassroomIds
     */
    public function sync(Contact $contact, int $organizationId, array $selectedStudentIds, string $newStudents, array $selectedClassroomIds, string $newClassrooms): void
    {
        $studentIds = $this->mergeStudentIds($organizationId, $selectedStudentIds, $newStudents);
        $classroomIds = $this->mergeClassroomIds($organizationId, $selectedClassroomIds, $newClassrooms);

        $this->replacePivot('contact_student', 'student_id', $contact->id, $organizationId, $studentIds);
        $this->replacePivot('classroom_contact', 'classroom_id', $contact->id, $organizationId, $classroomIds);

        // Dual-write retained only inside this legacy boundary until the school module is retired.
        $contact->forceFill([
            'student_name' => Student::query()->whereIn('id', $studentIds)->orderBy('name')->value('name'),
        ])->saveQuietly();
    }

    public function detach(Contact $contact): void
    {
        DB::table('contact_student')->where('contact_id', $contact->id)->where('organization_id', $contact->organization_id)->delete();
        DB::table('classroom_contact')->where('contact_id', $contact->id)->where('organization_id', $contact->organization_id)->delete();
    }

    /** @param array<int, int> $ids */
    private function replacePivot(string $table, string $relatedKey, int $contactId, int $organizationId, array $ids): void
    {
        DB::table($table)->where('contact_id', $contactId)->where('organization_id', $organizationId)->delete();
        $now = now();
        $rows = collect($ids)->unique()->map(fn (int $id) => [
            'organization_id' => $organizationId,
            'contact_id' => $contactId,
            $relatedKey => $id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($rows !== []) {
            DB::table($table)->insert($rows);
        }
    }

    /** @return array<int, int> */
    private function mergeStudentIds(int $organizationId, array $selectedIds, string $newNames): array
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->filter()->unique();
        foreach ($this->splitNames($newNames) as $name) {
            $ids->push(Student::query()->firstOrCreate(
                ['organization_id' => $organizationId, 'name' => $name],
                ['contact_type' => 'student', 'relationship' => 'student', 'is_active' => true]
            )->id);
        }

        return $ids->unique()->values()->all();
    }

    /** @return array<int, int> */
    private function mergeClassroomIds(int $organizationId, array $selectedIds, string $newNames): array
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->filter()->unique();
        foreach ($this->splitNames($newNames) as $name) {
            $ids->push(Classroom::query()->firstOrCreate(
                ['organization_id' => $organizationId, 'name' => $name],
                ['is_active' => true]
            )->id);
        }

        return $ids->unique()->values()->all();
    }

    /** @return array<int, string> */
    private function splitNames(string $value): array
    {
        return collect(preg_split('/[\r\n,;]+/', $value) ?: [])->map(fn ($item) => trim((string) $item))->filter()->unique()->values()->all();
    }
}
