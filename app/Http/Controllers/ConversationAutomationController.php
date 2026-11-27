<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Services\Messaging\ConversationHandoffService;
use App\Services\Scheduling\ServicesAutomationPolicy;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ConversationAutomationController extends Controller
{
    public function claim(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ConversationHandoffService $handoff): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && (int) $user->organization_id === (int) $conversation->organization_id, 403);

        return DB::transaction(function () use ($conversation, $permissions, $handoff, $user): JsonResponse {
            $locked = Conversation::query()->where('organization_id', $user->organization_id)->lockForUpdate()->findOrFail($conversation->id);
            if ((int) $locked->assigned_user_id === (int) $user->id) {
                return response()->json($this->automationPayload($locked));
            }
            abort_unless($permissions->canAssign($user, $locked), 409, 'conversation_not_available');
            $metadata = $locked->metadata ?? [];
            $context = (array) ($metadata['services_context'] ?? []);
            $context['version'] = (int) ($context['version'] ?? 0) + 1;
            $context['generation'] = (int) ($context['generation'] ?? 0) + 1;
            $context['handoff'] = true;
            $context['handoff_at'] = now()->toISOString();
            $context['handoff_reason'] = 'mobile_claim';
            $metadata['services_context'] = $context;
            $locked->forceFill([
                'assigned_user_id' => $user->id,
                'assigned_at' => now(),
                'status' => 'open',
                'metadata' => $metadata,
                'requires_human' => true,
                'bot_enabled' => false,
            ])->save();
            $event = $locked->events()->create([
                'organization_id' => $locked->organization_id,
                'department_id' => $locked->current_department_id,
                'user_id' => $user->id,
                'event_type' => 'conversation.assigned',
                'description' => 'Atendimento assumido pelo aplicativo.',
                'to_user_id' => $user->id,
            ]);
            $handoff->recordHumanTakeover($locked, $user, 'mobile_claim', $event);

            return response()->json($this->automationPayload($locked->fresh()));
        }, 3);
    }

    public function resume(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ServicesAutomationPolicy $automation): JsonResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:0']]);
        $user = $request->user();
        abort_unless($user && (int) $user->organization_id === (int) $conversation->organization_id && $permissions->canReply($user, $conversation), 403);

        return DB::transaction(function () use ($conversation, $data, $user, $automation): JsonResponse {
            $locked = Conversation::query()->where('organization_id', $user->organization_id)->lockForUpdate()->findOrFail($conversation->id);
            abort_unless($automation->enabled($locked), 403);
            abort_if($locked->status === 'closed', 409);
            $metadata = $locked->metadata ?? [];
            $old = (array) ($metadata['services_context'] ?? []);
            abort_unless((int) $data['expected_version'] === (int) ($old['version'] ?? 0), 409, 'stale_context');
            $state = array_intersect_key($old, array_flip([
                'version', 'generation', 'last_message_id', 'active_message_id', 'workflow_id', 'workflow_version',
                'schema_version', 'instance_id', 'event_id', 'pending_offer', 'offer', 'presented_options',
                'customer', 'appointment',
            ]));
            $configuration = $automation->configuration($locked);
            $state['workflow_id'] = $configuration['workflow_id'];
            $state['workflow_version'] = $configuration['workflow_version'];
            $state['instance_id'] = $locked->whatsapp_instance_id;
            $state['integration_application_id'] = $configuration['integration_application_id'];
            $state['schema_version'] = (int) ($old['schema_version'] ?? 1);
            $state['organization_id'] = $locked->organization_id;
            $state['conversation_id'] = $locked->id;
            $state['version'] = (int) ($old['version'] ?? 0) + 1;
            $state['generation'] = (int) ($old['generation'] ?? 0) + 1;
            $state['stage'] = isset($state['pending_offer']) ? 'confirm' : 'home';
            $state['handoff'] = false;
            $state['resumed_at'] = now()->toISOString();
            $state['expires_at'] = now()->addMinutes(30)->toISOString();
            if (! isset($state['pending_offer'])) {
                unset($state['offer']);
            }
            $metadata['services_context'] = $state;
            $locked->forceFill([
                'metadata' => $metadata, 'requires_human' => false, 'bot_enabled' => true,
                'assigned_user_id' => null, 'assigned_at' => null, 'status' => 'waiting',
            ])->save();
            ConversationEvent::create([
                'organization_id' => $locked->organization_id, 'conversation_id' => $locked->id,
                'user_id' => $user->id, 'event_type' => 'conversation.automation_resumed',
                'metadata' => ['context_version' => $state['version'], 'generation' => $state['generation']],
            ]);

            return response()->json($this->automationPayload($locked->fresh()) + ['status' => 'automation_resumed']);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function automationPayload(Conversation $conversation): array
    {
        $context = (array) data_get($conversation->metadata, 'services_context', []);

        return [
            'conversation_id' => $conversation->id,
            'assigned_user_id' => $conversation->assigned_user_id,
            'automation' => [
                'version' => (int) ($context['version'] ?? 0),
                'generation' => (int) ($context['generation'] ?? 0),
                'paused' => (bool) $conversation->requires_human || $conversation->assigned_user_id !== null,
                'enabled' => (bool) $conversation->bot_enabled,
            ],
        ];
    }
}
