<?php

namespace App\Jobs;

use App\Models\PlatformSetting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecordWorkerHeartbeat implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    public $timeout = 15;

    public function __construct(public readonly string $worker)
    {
        $this->onConnection(config('event_engine.connection'));
        $this->onQueue(match ($worker) {
            'event_worker' => 'events',
            'realtime_worker' => 'realtime',
            'automation_worker' => 'automations',
            default => 'default',
        });
    }

    public function handle(): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => $this->worker.'_heartbeat'],
            ['value' => ['at' => now()->toISOString()]],
        );
    }
}
