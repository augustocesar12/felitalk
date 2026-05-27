<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsappInstance extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'name',
        'provider',
        'instance_key',
        'base_url',
        'api_key',
        'phone_number',
        'status',
        'settings',
        'is_active',
        'mail_notifications_enabled',
        'mail_from_name',
        'mail_from_address',
        'mail_host',
        'mail_port',
        'mail_scheme',
        'mail_username',
        'mail_password',
        'last_connected_at',
        'mail_transport',
        'mail_api_key',
        'mail_api_url',
        'ai_base_url',
        'ai_api_key',
    ];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'settings' => 'array',
            'is_active' => 'boolean',
            'mail_notifications_enabled' => 'boolean',
            'mail_transport' => 'string',
            'mail_username' => 'encrypted',
            'mail_password' => 'encrypted',
            'mail_api_key' => 'encrypted',
            'mail_api_url' => 'string',
            'ai_base_url' => 'string',
            'ai_api_key' => 'encrypted',
            'last_connected_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function conversationMessages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class);
    }
}
