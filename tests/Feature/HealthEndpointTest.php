<?php

namespace Tests\Feature;

use App\Services\Operations\ReadinessProbe;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_liveness_is_public_and_minimal(): void
    {
        $this->getJson('/health/live')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }

    public function test_release_identification_is_public_and_safe(): void
    {
        config()->set('release', [
            'name' => 'phase-1.5',
            'commit_sha' => 'abc1234',
            'built_at' => '2026-09-14T12:00:00-03:00',
        ]);

        $this->getJson('/health/release')->assertOk()->assertExactJson([
            'release' => 'phase-1.5',
            'commit_sha' => 'abc1234',
            'built_at' => '2026-09-14T12:00:00-03:00',
            'environment' => 'testing',
        ]);
    }

    public function test_release_uses_the_marker_served_with_the_current_assets(): void
    {
        $originalPublicPath = public_path();
        $temporaryPublicPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'felitalk-release-'.bin2hex(random_bytes(8));
        mkdir($temporaryPublicPath);
        file_put_contents($temporaryPublicPath.DIRECTORY_SEPARATOR.'deploy-revision.txt', str_repeat('a', 40)."\n");

        try {
            app()->usePublicPath($temporaryPublicPath);
            $this->getJson('/health/release')
                ->assertOk()
                ->assertJsonPath('commit_sha', str_repeat('a', 40));
        } finally {
            app()->usePublicPath($originalPublicPath);
            unlink($temporaryPublicPath.DIRECTORY_SEPARATOR.'deploy-revision.txt');
            rmdir($temporaryPublicPath);
        }
    }

    public function test_readiness_checks_required_local_dependencies(): void
    {
        config()->set('health.readiness.queue', false);

        $this->getJson('/health/ready')
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.cache.status', 'ok')
            ->assertJsonPath('checks.storage.status', 'ok')
            ->assertJsonMissingPath('checks.queue');
    }

    public function test_readiness_probes_the_configured_attachment_disk_and_cleans_up(): void
    {
        Storage::fake('r2');
        config()->set('attachments.disk', 'r2');
        config()->set('health.readiness.database', false);
        config()->set('health.readiness.cache', false);
        config()->set('health.readiness.queue', false);

        $this->getJson('/health/ready')->assertOk()
            ->assertJsonPath('checks.storage.status', 'ok');
        $this->assertSame([], Storage::disk('r2')->allFiles('whatsapp-attachments'));
    }

    public function test_readiness_returns_503_without_leaking_failure_details(): void
    {
        $this->mock(ReadinessProbe::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn([
                'ready' => false,
                'checks' => [
                    'database' => ['status' => 'failed', 'latency_ms' => 2],
                ],
            ]);
        });

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'not_ready',
                'checks' => [
                    'database' => ['status' => 'failed', 'latency_ms' => 2],
                ],
            ])
            ->assertDontSee('password', false)
            ->assertDontSee('exception', false);
    }

    public function test_readiness_rejects_a_required_synchronous_queue(): void
    {
        config()->set('health.readiness.database', false);
        config()->set('health.readiness.cache', false);
        config()->set('health.readiness.storage', false);
        config()->set('health.readiness.queue', true);
        config()->set('queue.default', 'sync');

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('checks.queue.status', 'failed')
            ->assertJsonCount(1, 'checks');
    }

    public function test_readiness_rejects_event_engine_connection_not_consumed_by_versioned_workers(): void
    {
        config()->set('health.readiness.database', false);
        config()->set('health.readiness.cache', false);
        config()->set('health.readiness.storage', false);
        config()->set('health.readiness.queue', false);
        config()->set('health.readiness.event_queue', true);
        config()->set('queue.default', 'rabbitmq');
        config()->set('event_engine.connection', 'database');

        $this->getJson('/health/ready')->assertStatus(503)
            ->assertJsonPath('checks.event_queue.status', 'failed');
    }

    public function test_required_scheduler_heartbeat_cannot_be_silently_skipped(): void
    {
        config()->set('health.readiness.queue', false);
        config()->set('health.readiness.event_queue', false);
        config()->set('health.readiness.scheduler', true);
        Cache::forget('health:scheduler:last_seen');

        $this->getJson('/health/ready')->assertStatus(503)
            ->assertJsonPath('checks.scheduler.status', 'failed');
    }

    public function test_request_and_correlation_ids_are_returned(): void
    {
        $this->withHeaders([
            'X-Request-ID' => 'request-12345678',
            'X-Correlation-ID' => 'correlation-12345678',
        ])->getJson('/health/live')
            ->assertHeader('X-Request-ID', 'request-12345678')
            ->assertHeader('X-Correlation-ID', 'correlation-12345678');

        $this->assertSame([], Log::sharedContext());
    }

    public function test_unsafe_request_id_is_replaced(): void
    {
        $response = $this->withHeader('X-Request-ID', "invalid\nvalue")
            ->getJson('/health/live');

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f-]{36}\z/',
            (string) $response->headers->get('X-Request-ID')
        );
    }

    public function test_readiness_command_returns_success_for_healthy_dependencies(): void
    {
        config()->set('health.readiness.queue', false);

        $this->assertSame(0, Artisan::call('health:ready', ['--json' => true]));
        $this->assertStringContainsString('"status":"ready"', Artisan::output());
        $this->assertStringNotContainsString('password', Artisan::output());
    }
}
