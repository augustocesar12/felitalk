<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationRule extends Model
{
    protected $fillable = ['organization_id', 'name', 'description', 'trigger', 'conditions', 'actions', 'priority', 'enabled', 'stop_processing', 'version', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['conditions' => 'array', 'actions' => 'array', 'priority' => 'integer', 'enabled' => 'boolean', 'stop_processing' => 'boolean', 'version' => 'integer'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(RuleExecution::class);
    }
}
