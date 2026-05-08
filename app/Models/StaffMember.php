<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffMember extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'name',
        'staff_type',
        'registration_code',
        'phone',
        'email',
        'document',
        'department_name',
        'job_title',
        'notes',
        'is_active',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            'teacher' => 'Professor',
            'employee' => 'Colaborador',
            'manager' => 'Gestor',
            'contractor' => 'Terceiro',
            'other' => 'Outro',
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
}
