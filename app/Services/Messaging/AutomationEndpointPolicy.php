<?php

namespace App\Services\Messaging;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Schema;

class AutomationEndpointPolicy
{
    /** @return array<int, string> */
    public function allowedHosts(): array
    {
        $hosts = config('event_engine.webhook_hosts', []);

        if (Schema::hasTable('platform_settings')) {
            $hosts = array_merge($hosts, PlatformSetting::where('key', 'automation_webhook_hosts')->value('value') ?? []);
        }

        return collect($hosts)->map(fn ($host) => strtolower(trim((string) $host)))
            ->filter(fn ($host) => $host !== '' && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
            ->unique()->values()->all();
    }

    public function accepts(string $url): bool
    {
        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), $this->allowedHosts(), true);
    }
}
