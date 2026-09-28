<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerCompany extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'organization_id', 'legal_name', 'trade_name', 'tax_id_type', 'tax_id',
        'tax_id_normalized', 'email', 'phone', 'website', 'status',
        'department_id', 'responsible_user_id', 'notes', 'custom_data',
    ];

    protected function casts(): array
    {
        return ['custom_data' => 'array'];
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_DRAFT => 'Rascunho — aguardando validação',
            self::STATUS_ACTIVE => 'Ativa',
            self::STATUS_INACTIVE => 'Inativa',
        ];
    }

    public static function taxIdTypeOptions(): array
    {
        return [
            '' => 'Sem documento fiscal',
            'cnpj' => 'CNPJ — pessoa jurídica brasileira',
            'foreign' => 'Documento fiscal estrangeiro',
            'other' => 'Outro documento fiscal',
        ];
    }

    public static function normalizeTaxId(?string $value): ?string
    {
        $normalized = preg_replace('/[^\pL\pN]+/u', '', mb_strtoupper(trim((string) $value))) ?? '';

        return $normalized !== '' ? $normalized : null;
    }

    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'customer_company_contact')
            ->withPivot(['organization_id', 'role', 'position', 'is_primary', 'notes'])
            ->withTimestamps();
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function displayName(): string
    {
        return $this->trade_name ?: $this->legal_name;
    }
}
