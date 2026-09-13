<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrivacyRequest extends Model
{
    use HasFactory;

    public const TYPE_ACCESS = 'access';

    public const TYPE_CORRECTION = 'correction';

    public const TYPE_ANONYMIZATION = 'anonymization';

    public const TYPE_DELETION = 'deletion';

    public const TYPE_OBJECTION = 'objection';

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'organization_id',
        'contact_id',
        'requester_name',
        'requester_email',
        'requester_phone',
        'request_type',
        'status',
        'notes',
        'resolution_notes',
        'resolved_by',
        'resolved_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            self::TYPE_ACCESS => 'Acesso aos dados',
            self::TYPE_CORRECTION => 'Correcao',
            self::TYPE_ANONYMIZATION => 'Anonimizacao',
            self::TYPE_DELETION => 'Eliminacao',
            self::TYPE_OBJECTION => 'Oposicao',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_OPEN => 'Aberta',
            self::STATUS_IN_REVIEW => 'Em analise',
            self::STATUS_RESOLVED => 'Resolvida',
            self::STATUS_REJECTED => 'Negada',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
