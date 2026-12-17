<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantChannel extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['provider_token'];

    protected function casts(): array
    {
        return ['provider_token' => 'encrypted', 'is_active' => 'boolean'];
    }

    // Only for the existing provider connection service; never persist this adapter.
    public function providerInstance(): WhatsappInstance
    {
        return new WhatsappInstance([
            'provider' => 'evolution_go',
            'name' => $this->name,
            'instance_key' => $this->name,
            'remote_instance_id' => $this->remote_instance_id,
            'api_key' => $this->provider_token,
            'base_url' => config('services.evolution_go.base_url'),
            'settings' => ['driver' => 'evolution_go_native'],
        ]);
    }
}
