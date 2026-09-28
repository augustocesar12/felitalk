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

    public function customerCompanies(): BelongsToMany
    {
        return $this->belongsToMany(CustomerCompany::class, 'customer_company_contact')
            ->withPivot(['organization_id', 'role', 'position', 'is_primary', 'notes'])
            ->withTimestamps();
    }

    public function identities(): HasMany
    {
        return $this->hasMany(ContactIdentity::class);
    }

    public function externalReferences(): HasMany
    {
        return $this->hasMany(ExternalReference::class, 'entity_id')
            ->where('entity_type', self::class);
    }

    public function crmOpportunities(): HasMany
    {
        return $this->hasMany(CrmOpportunity::class);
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
