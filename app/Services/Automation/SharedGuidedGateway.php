<?php

namespace App\Services\Automation;

use App\Models\AutomationWebhook;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Services\Features\EntitlementService;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Messaging\WebhookSignature;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;

final class SharedGuidedGateway
{
    public function resolve(Request $request): array
    {
        $this->authenticate($request);
        $data = $request->validate([
            'raw_body' => ['required', 'string', 'max:100000'],
            'event_id' => ['required', 'uuid'],
            'timestamp' => ['required', 'string', 'max:12'],
            'signature' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'signature_version' => ['required', 'in:v1'],
        ]);
        $body = json_decode($data['raw_body'], true);
        abort_unless(is_array($body) && ($body['id'] ?? $body['event_id'] ?? null) === $data['event_id'], 403);
        $type = $body['event'] ?? $body['type'] ?? null;
        $organizationId = filter_var($body['tenant_id'] ?? $body['organization_id'] ?? null, FILTER_VALIDATE_INT);
        abort_unless($organizationId > 0, 403);

        if ($type === 'automation.test') {
            abort_unless(($body['schema_version'] ?? null) === 1 && data_get($body, 'data.test') === true, 403);
            $matches = AutomationWebhook::query()->where('organization_id', $organizationId)
                ->where('webhook_url', config('event_engine.shared_guided_webhook_url'))->get()
                ->filter(fn (AutomationWebhook $hook) => $this->signatureMatches($hook, $data));
            abort_unless($matches->isNotEmpty(), 403);

            return ['test' => true, 'body' => $body];
        }

        abort_unless(in_array($type, ['message.received', 'message.transcribed'], true)
            && ($body['version'] ?? null) === 1, 403);
        $event = DomainEvent::query()->where('event_id', $data['event_id'])->where('organization_id', $organizationId)
            ->where('type', $type)->where('status', 'completed')->first();
        abort_unless($event && (int) $event->conversation_id > 0
            && (int) data_get($body, 'data.conversation_id') === (int) $event->conversation_id
            && (int) data_get($body, 'data.id') === (int) data_get($event->payload, 'message_id'), 403);
        $matches = EventDelivery::query()->with('webhook')->where('domain_event_id', $event->id)
            ->whereIn('status', ['pending', 'delivered'])->get()
            ->filter(fn (EventDelivery $delivery) => $this->eligibleReceiver($delivery->webhook, $event)
                && $this->signatureMatches($delivery->webhook, $data));
        abort_unless($matches->count() === 1, 403);
        $delivery = $matches->first();
        if (! $this->eligibleMessage($event)) {
            return ['test' => false, 'ignored' => true, 'body' => $body];
        }
        [$organization, $application, $mode] = $this->binding($request, $event, $delivery);
        $operational = $this->operational($delivery, $mode);
        $expires = min(time() + 300, (int) $data['timestamp'] + min(300, (int) config('event_engine.replay_window_seconds', 300)));
        abort_unless($expires > time(), 403);
        $grant = Crypt::encryptString(json_encode([
            'purpose' => 'shared-guided-v1', 'delivery_id' => $delivery->id, 'event_id' => $event->event_id,
            'application_id' => $application->id, 'expires' => $expires, 'operational' => $operational,
            'receiver_hash' => hash('sha256', (string) $delivery->webhook->secret),
            'application_hash' => $application->secret_hash,
        ], JSON_THROW_ON_ERROR));

        return [
            'test' => false, 'body' => $body, 'grant' => $grant,
            'timezone' => $organization->timezone ?: 'America/Sao_Paulo',
            'operational' => $operational,
        ];
    }

    public function authorizeTurn(Request $request): array
    {
        $this->authenticate($request);
        $token = (string) $request->header('X-FeliTalk-Event-Grant');
        abort_unless($token !== '' && strlen($token) <= 4096, 403);
        try {
            $grant = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            abort(403);
        }
        abort_unless(is_array($grant) && ($grant['purpose'] ?? null) === 'shared-guided-v1'
            && (int) ($grant['expires'] ?? 0) > time(), 403);
        $delivery = EventDelivery::query()->with(['event', 'webhook'])->find($grant['delivery_id'] ?? null);
        $event = $delivery?->event;
        abort_unless($event && $event->event_id === ($grant['event_id'] ?? null)
            && $this->eligibleReceiver($delivery->webhook, $event) && $this->eligibleMessage($event), 403);
        [$organization, $application, $mode] = $this->binding($request, $event, $delivery);
        abort_unless((int) $application->id === (int) ($grant['application_id'] ?? 0)
            && hash_equals($application->secret_hash, (string) ($grant['application_hash'] ?? ''))
            && hash_equals(hash('sha256', (string) $delivery->webhook->secret), (string) ($grant['receiver_hash'] ?? '')), 403);
        if ($request->isMethod('GET')) {
            abort_unless((string) $request->route('conversation') === (string) $event->conversation_id, 403);
        } else {
            abort_unless((string) $request->input('organization_id') === (string) $organization->id
                && (string) $request->input('conversation_id') === (string) $event->conversation_id
                && (string) $request->input('message_id') === (string) data_get($event->payload, 'message_id')
                && $request->input('event_id') === $event->event_id
                && $request->header('Idempotency-Key') === $event->event_id, 403);
            if ($request->routeIs('shared-guided.events')) {
                abort_unless(($grant['operational'] ?? false) === true && $this->operational($delivery, $mode), 403);
                abort_unless(is_int($request->input('expected_context_version')) && $request->input('expected_context_version') >= 0, 422);
            }
        }

        return [$organization, $application];
    }

    private function authenticate(Request $request): void
    {
        $hash = (string) config('event_engine.shared_guided_bearer_hash');
        $secret = $request->bearerToken();
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $hash) === 1
            && is_string($secret) && strlen($secret) >= 32
            && hash_equals($hash, hash('sha256', $secret)), 401);
        $url = (string) config('event_engine.shared_guided_webhook_url');
        abort_unless($url !== '' && app(AutomationEndpointPolicy::class)->accepts($url), 403);
    }

    private function eligibleReceiver(?AutomationWebhook $hook, DomainEvent $event): bool
    {
        return $hook && $hook->receivesDomainEvents()
            && (int) $hook->organization_id === (int) $event->organization_id
            && $hook->event_name === $event->type
            && $hook->webhook_url === config('event_engine.shared_guided_webhook_url');
    }

    private function operational(EventDelivery $delivery, string $mode): bool
    {
        return $mode === 'operational'
            && $delivery->webhook->environment === 'production'
            && $delivery->webhook->release_status === 'production'
            && $delivery->webhook->last_test_status === 'success';
    }

    private function eligibleMessage(DomainEvent $event): bool
    {
        $message = ConversationMessage::query()->where('organization_id', $event->organization_id)
            ->where('conversation_id', $event->conversation_id)->find(data_get($event->payload, 'message_id'));

        return $message && $message->direction === 'inbound' && $message->sender_type === 'contact'
            && $message->status === 'received'
            && $message->message_type === ($event->type === 'message.transcribed' ? 'audio' : 'text');
    }

    private function signatureMatches(AutomationWebhook $hook, array $data): bool
    {
        return filled($hook->secret) && app(WebhookSignature::class)->verify(
            $data['raw_body'], $hook->secret, $data['timestamp'], $data['signature']
        );
    }

    private function binding(Request $request, DomainEvent $event, EventDelivery $delivery): array
    {
        abort_unless($event->status === 'completed' && in_array($event->type, ['message.received', 'message.transcribed'], true)
            && in_array($delivery->status, ['pending', 'delivered'], true), 403);
        $organization = Organization::query()->find($event->organization_id);
        $binding = data_get($organization?->settings, 'shared_guided_scheduling', []);
        $mode = $binding['mode'] ?? 'disabled';
        abort_unless($organization?->is_active && $organization->isCommerciallyAuthorized()
            && in_array($mode, ['shadow', 'operational'], true), 403);
        foreach (['attendance', 'automation', 'scheduling.enabled'] as $feature) {
            abort_unless(app(EntitlementService::class)->allows($organization, $feature), 403);
        }
        $application = IntegrationApplication::query()->where('organization_id', $organization->id)
            ->find($binding['application_id'] ?? null);
        abort_unless($application?->is_active && ! $application->expires_at?->isPast()
            && in_array('messages:send', $application->permissions ?? [], true)
            && (($application->allowed_ips ?? []) === [] || in_array($request->ip(), $application->allowed_ips, true)), 403);
        $rateKey = 'integration:'.$application->id;
        abort_if(RateLimiter::tooManyAttempts($rateKey, max(1, min(600, (int) ($application->rate_limit_per_minute ?? 60)))), 429);
        RateLimiter::hit($rateKey, 60);
        $application->update(['last_used_at' => now()]);

        return [$organization, $application, $mode];
    }
}
