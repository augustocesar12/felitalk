<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contact extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'name',
        'phone',
        'email',
        'document',
        'contact_type',
        'is_active',
        'student_name',
        'relationship',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            'unknown' => 'Nao definido',
            'student' => 'Aluno',
            'parent' => 'Responsavel',
            'candidate' => 'Candidato',
            'prospect' => 'Lead / interessado',
            'supplier' => 'Fornecedor',
            'employee' => 'Colaborador',
            'community' => 'Comunidade',
        ];
    }

    public static function typeLabel(?string $type): string
    {
        return self::typeOptions()[$type ?? ''] ?? ucfirst((string) $type);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function crmOpportunities(): HasMany
    {
        return $this->hasMany(CrmOpportunity::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'contact_student')
            ->withPivot(['organization_id'])
            ->withTimestamps();
    }

    public function classrooms(): BelongsToMany
    {
        return $this->belongsToMany(Classroom::class, 'classroom_contact')
            ->withPivot(['organization_id'])
            ->withTimestamps();
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'contact_tag')
            ->withPivot(['organization_id'])
            ->withTimestamps();
    }

    public function photoUrl(): ?string
    {
        $url = trim((string) (($this->metadata ?? [])['photo_url'] ?? ''));

        return $url !== '' ? $url : null;
    }
}
