<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VideoParticipant extends Model
{
    protected $fillable = ['organization_id', 'video_room_id', 'user_id', 'contact_id', 'identity', 'display_name', 'role', 'permissions', 'joined_at', 'left_at'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'joined_at' => 'datetime', 'left_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(VideoRoom::class, 'video_room_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
