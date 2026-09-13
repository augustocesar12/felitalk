<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetaEmbeddedSignupSetting extends Model
{
    protected $fillable = [
        'app_id',
        'app_secret',
        'configuration_id',
        'business_id',
        'system_user_token',
        'verify_token',
        'graph_version',
        'is_active',
        'last_tested_at',
        'last_test_status',
        'last_test_message',
        'platform_waba_id',
        'platform_phone_number_id',
        'platform_phone_number',
        'platform_verified_name',
        'platform_quality_rating',
        'platform_code_verification_status',
        'platform_two_step_pin',
        'platform_phone_registered_at',
        'platform_phone_last_status',
        'platform_phone_last_message',
    ];

    protected function casts(): array
    {
        return [
            'app_secret' => 'encrypted',
            'system_user_token' => 'encrypted',
            'verify_token' => 'encrypted',
            'is_active' => 'boolean',
            'last_tested_at' => 'datetime',
            'platform_two_step_pin' => 'encrypted',
            'platform_phone_registered_at' => 'datetime',
        ];
    }

    public static function active(): ?self
    {
        return static::query()->where('is_active', true)->latest('id')->first();
    }

    public function isReady(): bool
    {
        return filled($this->app_id)
            && filled($this->app_secret)
            && filled($this->configuration_id)
            && filled($this->verify_token);
    }
}
