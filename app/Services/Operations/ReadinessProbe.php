<?php

namespace App\Services\Operations;

use App\Models\PlatformSetting;
use App\Services\Storage\AttachmentStorageService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

class ReadinessProbe
{
    /**
     * @return array{ready: bool, checks: array<string, array{status: string, latency_ms: int}>}
     */
    public function run(): array
    {
        $checks = [];

        if (config('health.readiness.database', true)) {
            $checks['database'] = $this->check(fn () => DB::select('select 1'));
        }

        if (config('health.readiness.cache', true)) {
            $checks['cache'] = $this->check(function (): void {
                $key = 'health:readiness:'.Str::uuid();
                Cache::put($key, 'ready', 10);

                try {
                    if (Cache::get($key) !== 'ready') {
                        throw new \RuntimeException('Cache round-trip failed.');
                    }
                } finally {
                    Cache::forget($key);
                }
            });
        }

        if (config('health.readiness.storage', true)) {
            $checks['storage'] = $this->check(function (): void {
                // Probe the private media root used by inbound and outbound
                // attachments. A root-only check can stay green while this
                // nested directory is owned by the deploy user and PHP-FPM
                // cannot create a conversation directory below it.
                $path = 'whatsapp-attachments/.readiness-'.Str::uuid().'.tmp';
                $disk = app(AttachmentStorageService::class)->diskFor((string) config('attachments.disk', 'local'));

                try {
                    if (! $disk->put($path, 'ready') || ! $disk->exists($path)) {
                        throw new \RuntimeException('Storage round-trip failed.');
                    }
                } finally {
                    if ($disk->exists($path) && ! $disk->delete($path)) {
                        throw new \RuntimeException('Storage readiness object could not be cleaned up.');
                    }
                }
            });
        }

        if (config('health.readiness.queue', false)) {
            $checks['queue'] = $this->check(function (): void {
                $connection = (string) config('queue.default');
                $this->checkQueueConnection($connection, (string) config('queue.connections.'.$connection.'.queue', 'default'));
            });
        }

        if (config('health.readiness.event_queue', false)) {
            $checks['event_queue'] = $this->check(function (): void {
                $connection = (string) config('event_engine.connection');
                // Versioned Supervisor templates consume the same RabbitMQ broker.
                if ($connection !== (string) config('queue.default')) {
                    throw new \RuntimeException('Event queue and worker connection differ.');
                }
                $this->checkQueueConnection($connection, 'events');
            });
        }

        foreach (['event_worker', 'realtime_worker', 'automation_worker', 'background_worker', 'payment_worker', 'transcription_worker'] as $worker) {
            if (config("health.readiness.{$worker}", false)) {
                $checks[$worker] = $this->heartbeatCheck($worker.'_heartbeat');
            }
        }

        if (config('health.readiness.scheduler', false)) {
            $checks['scheduler'] = $this->check(function (): void {
                $lastSeen = Cache::get('health:scheduler:last_seen');
                if (! $lastSeen || CarbonImmutable::parse($lastSeen)->lt(now()->subMinutes((int) config('health.heartbeat_ttl_minutes', 5)))) {
                    throw new \RuntimeException('Scheduler heartbeat is stale.');
                }
            });
        }

        if (config('health.readiness.reverb', false)) {
            $checks['reverb'] = $this->check(function (): void {
                $host = (string) config('reverb.servers.reverb.host', '127.0.0.1');
                $port = (int) config('reverb.servers.reverb.port', 8080);
                $socket = @fsockopen($host === '0.0.0.0' ? '127.0.0.1' : $host, $port, $errorCode, $errorMessage, 1);
                if (! is_resource($socket)) {
                    throw new \RuntimeException('Realtime endpoint is unavailable.');
                }
                fclose($socket);
            });
        }

        return [
            'ready' => collect($checks)->every(fn (array $check): bool => $check['status'] === 'ok'),
            'checks' => $checks,
        ];
    }

    /** @return array{status: string, latency_ms: int} */
    private function heartbeatCheck(string $key): array
    {
        return $this->check(function () use ($key): void {
            $at = data_get(PlatformSetting::query()->where('key', $key)->value('value'), 'at');
            if (! $at || CarbonImmutable::parse($at)->lt(now()->subMinutes((int) config('health.heartbeat_ttl_minutes', 5)))) {
                throw new \RuntimeException('Worker heartbeat is stale.');
            }
        });
    }

    private function checkQueueConnection(string $connection, string $queue): void
    {
        if (in_array($connection, ['sync', 'null', 'deferred', 'background'], true)
            || (filled(config('health.required_queue_connection')) && $connection !== config('health.required_queue_connection'))) {
            throw new \RuntimeException('Required asynchronous queue connection is unavailable.');
        }
        Queue::connection($connection)->size($queue);
    }

    /**
     * Deliberately returns only a stable status and timing. Exception messages can
     * contain hosts, paths, usernames or other deployment details.
     *
     * @return array{status: string, latency_ms: int}
     */
    private function check(callable $probe): array
    {
        $startedAt = hrtime(true);

        try {
            $probe();
            $status = 'ok';
        } catch (Throwable) {
            $status = 'failed';
        }

        return [
            'status' => $status,
            'latency_ms' => max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000)),
        ];
    }
}
