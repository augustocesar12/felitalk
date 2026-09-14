<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Opportunity extends Model
{
    protected $fillable = [
        'organization_id', 'pipeline_id', 'pipeline_stage_id', 'contact_id', 'conversation_id',
        'owner_id', 'department_id', 'title', 'description', 'source', 'channel', 'estimated_value',
        'probability', 'expected_close_date', 'status', 'won_at', 'lost_at', 'lost_reason', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'estimated_value' => 'integer', 'probability' => 'integer', 'expected_close_date' => 'date',
            'won_at' => 'datetime', 'lost_at' => 'datetime', 'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(OpportunityActivity::class)->orderBy('occurred_at');
    }
}
