<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RuleExecution extends Model
{
    protected $fillable = ['execution_id', 'organization_id', 'automation_rule_id', 'domain_event_id', 'conversation_id', 'status', 'matched_conditions', 'executed_actions', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['matched_conditions' => 'array', 'executed_actions' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }

    public function domainEvent(): BelongsTo
    {
        return $this->belongsTo(DomainEvent::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
