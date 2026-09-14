<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class RealtimeTelemetryController extends Controller
{
    public function __construct(private readonly ConversationPermissionService $permissionService) {}

    public function __invoke(Request $request): Response
    {
        $validated = $request->validate([
            'conversation_id' => ['nullable', 'integer', 'min:1'],
            'message_id' => ['nullable', 'integer', 'min:1'],
            'cursor' => ['nullable', 'integer', 'min:1'],
            'correlation_id' => ['nullable', 'string', 'max:128'],
            'broadcast_dispatched_at' => ['nullable', 'date'],
            'client_received_at' => ['required', 'date'],
            'ui_rendered_at' => ['required', 'date'],
            'transport' => ['required', 'in:websocket,reconciliation'],
        ]);

        $conversationId = (int) ($validated['conversation_id'] ?? 0);
        if ($conversationId) {
            $conversation = Conversation::query()
                ->where('organization_id', $request->user()->organization_id)
                ->findOrFail($conversationId);
            abort_unless($this->permissionService->canView($request->user(), $conversation), 403);
        }

        $clientReceived = Carbon::parse($validated['client_received_at']);
        $uiRendered = Carbon::parse($validated['ui_rendered_at']);
        $broadcastDispatched = isset($validated['broadcast_dispatched_at'])
            ? Carbon::parse($validated['broadcast_dispatched_at'])
            : null;

        Log::channel('realtime')->info('Realtime update rendered by client.', [
            'stage' => 'ui_rendered',
            'organization_id' => (int) $request->user()->organization_id,
            'conversation_id' => $conversationId ?: null,
            'message_id' => $validated['message_id'] ?? null,
            'cursor' => $validated['cursor'] ?? null,
            'correlation_id' => $validated['correlation_id'] ?? null,
            'transport' => $validated['transport'],
            'broadcast_dispatched_at' => $broadcastDispatched?->toISOString(),
            'client_received_at' => $clientReceived->toISOString(),
            'ui_rendered_at' => $uiRendered->toISOString(),
            'broadcast_to_browser_ms' => $broadcastDispatched?->diffInMilliseconds($clientReceived),
            'browser_render_ms' => $clientReceived->diffInMilliseconds($uiRendered),
        ]);

        if ($cursor = (int) ($validated['cursor'] ?? 0)) {
            ConversationChange::query()
                ->where('organization_id', $request->user()->organization_id)
                ->whereKey($cursor)
                ->update([
                    'client_received_at' => $clientReceived,
                    'ui_rendered_at' => $uiRendered,
                ]);
        }

        return response()->noContent();
    }
}
