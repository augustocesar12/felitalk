<?php

namespace App\Http\Controllers;

use App\Models\AssistantChannel;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantEnvelope;
use App\Services\Assistant\AssistantIngress;
use App\Services\Assistant\AssistantIngressDiagnostics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AssistantWebhookController extends Controller
{
    public function __invoke(Request $request, string $channel, AssistantAccess $access, AssistantIngress $ingress): JsonResponse
    {
        if (! config('assistant.enabled') || ! config('assistant.processing_enabled')) {
            return response()->json(['ignored' => true]);
        }
        abort_if(strlen($request->getContent()) > 12 * 1024 * 1024, 413);
        $instance = AssistantChannel::query()->where('public_id', $channel)->first();
        $token = $request->input('instanceToken');
        $remote = $request->input('instanceId');
        if (! $instance || ! is_string($token) || ! is_string($remote) || blank($instance->provider_token)
            || ! hash_equals((string) $instance->provider_token, $token)
            || ! hash_equals((string) $instance->remote_instance_id, $remote)) {
            abort(401);
        }
        if (! $access->usableChannel($instance)) {
            AssistantIngressDiagnostics::rejected((int) $instance->id, 'channel_unusable');
            return response()->json(['ignored' => true]);
        }
        if ($event = AssistantEnvelope::parse($request->all(), (string) $instance->bot_jid)) {
            $ingress->accept($instance, $event);
        } else {
            AssistantIngressDiagnostics::rejected((int) $instance->id, 'envelope_rejected',
                AssistantIngressDiagnostics::envelopeSummary($request->all()));
        }

        return response()->json(['ok' => true]);
    }
}
