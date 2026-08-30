<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_FINISHED = 'finished';

    protected $fillable = ['organization_id', 'name', 'description', 'location', 'starts_at', 'sales_start_at', 'sales_end_at', 'status', 'lock_minutes', 'allocation_strategy', 'allow_split_tables', 'available_to_all_enabled_departments', 'metadata'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'sales_start_at' => 'datetime', 'sales_end_at' => 'datetime', 'lock_minutes' => 'integer', 'allow_split_tables' => 'boolean', 'available_to_all_enabled_departments' => 'boolean', 'metadata' => 'array'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'event_department')->withTimestamps();
    }

    public function sectors(): HasMany
    {
        return $this->hasMany(EventSector::class)->orderBy('sequence')->orderBy('name');
    }

    public function tables(): HasMany
    {
        return $this->hasMany(EventTable::class);
    }

    public function carts(): HasMany
    {
        return $this->hasMany(EventCart::class);
    }

    public function salesAreOpen(): bool
    {
        return $this->status === self::STATUS_ACTIVE && now()->betweenIncluded($this->sales_start_at, $this->sales_end_at);
    }

    public function authorizesDepartment(Department $department): bool
    {
        if (! $department->event_table_sales_enabled || $department->organization_id !== $this->organization_id) {
            return false;
        }

        return $this->available_to_all_enabled_departments || $this->departments()->whereKey($department->id)->exists();
    }
}
