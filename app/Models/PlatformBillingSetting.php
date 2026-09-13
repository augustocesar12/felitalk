<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class PlatformBillingSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['api_token', 'webhook_secret'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function setApiTokenAttribute(string $value): void
    {
        $this->attributes['api_token'] = Crypt::encryptString($value);
    }

    public function getApiTokenAttribute(string $value): string
    {
        return Crypt::decryptString($value);
    }

    public function setWebhookSecretAttribute(string $value): void
    {
        $this->attributes['webhook_secret'] = Crypt::encryptString($value);
    }

    public function getWebhookSecretAttribute(string $value): string
    {
        return Crypt::decryptString($value);
    }
}
