<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class AutomationWebhook extends Model
{
    use HasFactory;

    protected $hidden = ['secret'];

    public function setSecretAttribute($value): void
    {
        $this->attributes['secret'] = $value === null ? null : Crypt::encryptString($value);
    }

    public function getSecretAttribute($value): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        } // Legacy records.
    }

    protected $fillable = [
        'organization_id',
        'name',
        'event_name',
        'environment',
        'release_status',
        'workflow_version',
        'webhook_url',
        'secret',
        'is_active',
        'consecutive_failures',
        'last_http_status',
        'last_response_ms',
        'last_tested_at',
        'last_test_status',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_tested_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(EventDelivery::class);
    }

    public function scopeEligibleForDomainEvent(Builder $query, int $organizationId, string $eventName): Builder
    {
        return $query
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('event_name', $eventName === 'message.transcribed' ? [$eventName] : [$eventName, '*'])
            ->where(function (Builder $query) {
                $query->where(function (Builder $query) {
                    $query->where('environment', 'testing')
                        ->where('release_status', 'homologation');
                })->orWhere(function (Builder $query) {
                    $query->where('environment', 'production')
                        ->where('release_status', 'production');
                });
            });
    }

    public function receivesDomainEvents(): bool
    {
        return $this->is_active && (
            ($this->environment === 'testing' && $this->release_status === 'homologation')
            || ($this->environment === 'production' && $this->release_status === 'production')
        );
    }
}
