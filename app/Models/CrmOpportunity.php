<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmOpportunity extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'contact_id',
        'conversation_id',
        'assigned_user_id',
        'title',
        'stage',
        'value',
        'probability',
        'source',
        'next_action_at',
        'next_action',
        'notes',
        'lost_reason',
        'won_at',
        'lost_at',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'probability' => 'integer',
            'next_action_at' => 'datetime',
            'won_at' => 'datetime',
            'lost_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function stageOptions(): array
    {
        return [
            'new' => 'Novo contato',
            'qualification' => 'Qualificacao',
            'visit_scheduled' => 'Visita agendada',
            'proposal' => 'Proposta enviada',
            'won' => 'Matricula concluida',
        ];
    }

    public static function stageLabel(?string $stage): string
    {
        return self::stageOptions()[$stage ?? ''] ?? ucfirst((string) $stage);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
