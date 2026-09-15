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
        $this->onConnection(config(in_array($worker, ['background_worker', 'payment_worker', 'transcription_worker'], true)
            ? 'queue.default' : 'event_engine.connection'));
        $this->onQueue(match ($worker) {
            'event_worker' => 'events',
            'realtime_worker' => 'realtime',
            'automation_worker' => 'automations',
            'payment_worker' => 'payments',
            'transcription_worker' => config('services.openai.transcription_queue', 'transcriptions'),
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
