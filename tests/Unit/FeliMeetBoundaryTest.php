<?php

namespace Tests\Unit;

use App\Contracts\Meetings\MeetingProvider;
use App\Data\Meetings\CreateMeetingDTO;
use App\Data\Meetings\MeetingWebhookDTO;
use App\Exceptions\MeetingProviderException;
use App\Services\Meetings\FeliMeetApiAdapter;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeliMeetBoundaryTest extends TestCase
{
    public function test_provider_is_bound_but_disabled_by_default(): void
    {
        config()->set('felimeet.enabled', false);

        $provider = app(MeetingProvider::class);

        $this->assertInstanceOf(FeliMeetApiAdapter::class, $provider);
        $this->expectException(MeetingProviderException::class);
        $provider->create(new CreateMeetingDTO(1, 'Optional meeting'));
    }

    public function test_adapter_maps_draft_api_without_exposing_secret_to_payload(): void
    {
        config()->set('felimeet.enabled', true);
        config()->set('felimeet.base_url', 'https://meet.example.test');
        config()->set('felimeet.client_id', 'client-id');
        config()->set('felimeet.client_secret', 'backend-secret');
        Http::fake([
            'meet.example.test/api/v1/meetings' => Http::response(['id' => 'meeting-1', 'status' => 'created']),
        ]);

        $meeting = app(MeetingProvider::class)->create(new CreateMeetingDTO(7, 'Support call', 11));

        $this->assertSame('meeting-1', $meeting->id);
        Http::assertSent(function ($request): bool {
            $authorization = $request->header('Authorization')[0] ?? '';

            return $request->url() === 'https://meet.example.test/api/v1/meetings'
                && $request['organization_id'] === 7
                && $request['conversation_id'] === 11
                && ! str_contains($request->body(), 'backend-secret')
                && str_starts_with($authorization, 'Basic ');
        });
    }

    public function test_webhook_contract_uses_an_explicit_event_allowlist(): void
    {
        $webhook = MeetingWebhookDTO::fromArray([
            'event' => 'participant.joined',
            'meeting_id' => 'meeting-1',
            'participant_id' => 'person-1',
            'occurred_at' => now()->toISOString(),
        ]);

        $this->assertSame('participant.joined', $webhook->event);
        $this->assertSame('meeting-1', $webhook->meetingId);
    }
}
