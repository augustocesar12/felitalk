<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VideoRoom extends Model
{
    protected $fillable = ['public_id', 'organization_id', 'conversation_id', 'contact_id', 'opportunity_id', 'created_by', 'provider', 'provider_room_name', 'status', 'starts_at', 'ended_at', 'expires_at', 'metadata'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ended_at' => 'datetime', 'expires_at' => 'datetime', 'metadata' => 'array'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(VideoParticipant::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(VideoSession::class);
    }

    public function invites(): HasMany
    {
        return $this->hasMany(VideoInvite::class);
    }
}
