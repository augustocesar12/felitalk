<?php

namespace App\Models;

use App\Support\PhoneNumber;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class WhatsappInstance extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'name',
        'provider',
        'instance_key',
        'remote_instance_id',
        'base_url',
        'api_key',
        'phone_number',
        'status',
        'provisioning_error',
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
        'pairing_expires_at',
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
            'pairing_expires_at' => 'datetime',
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

    public function isEvolutionProvider(): bool
    {
        return $this->provider === 'evolution_go';
    }

    public function displayPhoneNumber(): ?string
    {
        $observed = $this->isEvolutionProvider()
            ? PhoneNumber::normalize($this->settings['evolution_connected_phone_number'] ?? null)
            : null;

        return $observed ?: $this->phone_number;
    }

    public function isCloudApiProvider(): bool
    {
        return $this->provider === 'whatsapp_cloud_api';
    }

    public function isMetaManagedCloudApi(): bool
    {
        $settings = $this->settings ?? [];

        return $this->isCloudApiProvider() && (
            ($settings['cloud_api_authorization_flow'] ?? null) === 'embedded_signup'
            || ($settings['cloud_api_connection_mode'] ?? null) === 'embedded_signup'
        );
    }

    public function cloudApiAccessToken(): ?string
    {
        $settings = $this->settings ?? [];
        $token = $this->decryptCloudApiSecret($settings['cloud_api_access_token'] ?? null);

        return $token !== '' ? $token : null;
    }

    public function cloudApiPhoneNumberId(): ?string
    {
        $settings = $this->settings ?? [];
        $phoneNumberId = trim((string) ($settings['cloud_api_phone_number_id'] ?? ''));

        return $phoneNumberId !== '' ? $phoneNumberId : null;
    }

    public function cloudApiBusinessAccountId(): ?string
    {
        $settings = $this->settings ?? [];
        $businessAccountId = trim((string) ($settings['cloud_api_business_account_id'] ?? ''));

        return $businessAccountId !== '' ? $businessAccountId : null;
    }

    public function cloudApiVerifyToken(): ?string
    {
        $settings = $this->settings ?? [];
        $verifyToken = trim((string) ($settings['cloud_api_verify_token'] ?? ''));

        return $verifyToken !== '' ? $verifyToken : null;
    }

    public function cloudApiAppSecret(): ?string
    {
        $settings = $this->settings ?? [];
        $appSecret = $this->decryptCloudApiSecret($settings['cloud_api_app_secret'] ?? null);

        return $appSecret !== '' ? $appSecret : null;
    }

    public function cloudApiWebhookUrl(): ?string
    {
        $settings = $this->settings ?? [];
        $webhookUrl = trim((string) ($settings['cloud_api_webhook_url'] ?? ''));

        return $webhookUrl !== '' ? $webhookUrl : null;
    }

    public function cloudApiVersion(): string
    {
        $settings = $this->settings ?? [];
        $version = trim((string) ($settings['cloud_api_version'] ?? ''));

        return $version !== '' ? $version : 'v23.0';
    }

    public function hasCloudApiCredentials(): bool
    {
        return $this->cloudApiAccessToken() !== null
            && $this->cloudApiPhoneNumberId() !== null;
    }

    public function canSendOutboundMessages(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isCloudApiProvider()) {
            return filled($this->base_url)
                && filled($this->instance_key)
                && $this->hasCloudApiCredentials();
        }

        return filled($this->base_url)
            && filled($this->instance_key)
            && filled($this->api_key);
    }

    private function decryptCloudApiSecret(mixed $value): string
    {
        $secret = trim((string) $value);

        if ($secret === '') {
            return '';
        }

        if (! str_starts_with($secret, 'enc::')) {
            return $secret;
        }

        try {
            return trim(Crypt::decryptString(substr($secret, 5)));
        } catch (DecryptException) {
            return '';
        }
    }
}
