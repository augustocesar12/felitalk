<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Services\Messaging\ConversationHandoffService;
use App\Services\Scheduling\ServicesAutomationPolicy;
use App\Services\WhatsApp\ConversationPermissionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ConversationAutomationController extends Controller
{
    public function resumeWeb(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ServicesAutomationPolicy $automation): RedirectResponse
    {
        $this->resume($request, $conversation, $permissions, $automation);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Atendimento automático retomado com sucesso.');
    }

    public function reopenWeb(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ConversationHandoffService $handoff, ServicesAutomationPolicy $automation): RedirectResponse
    {
        $this->reopen($request, $conversation, $permissions, $handoff, $automation);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Atendimento reaberto e devolvido à automação.');
    }

    public function claim(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ConversationHandoffService $handoff, ServicesAutomationPolicy $automation): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && (int) $user->organization_id === (int) $conversation->organization_id, 403);

        return DB::transaction(function () use ($conversation, $permissions, $handoff, $automation, $user): JsonResponse {
            $locked = Conversation::query()->where('organization_id', $user->organization_id)->lockForUpdate()->findOrFail($conversation->id);
            if ((int) $locked->assigned_user_id === (int) $user->id) {
                return response()->json($this->automationPayload($locked, $automation));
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

            return response()->json($this->automationPayload($locked->fresh(), $automation));
        }, 3);
    }

    public function resume(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ServicesAutomationPolicy $automation): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'mode' => ['nullable', 'in:continue,restart'],
        ]);
        $user = $request->user();
        abort_unless($user && (int) $user->organization_id === (int) $conversation->organization_id && $permissions->canReply($user, $conversation), 403);

        return DB::transaction(function () use ($conversation, $data, $user, $automation): JsonResponse {
            $locked = Conversation::query()->where('organization_id', $user->organization_id)->lockForUpdate()->findOrFail($conversation->id);
            abort_if($locked->status === 'closed', 409);
            $metadata = $locked->metadata ?? [];
            $engine = $automation->engine($locked);
            $mode = (string) ($data['mode'] ?? 'continue');
            $key = $engine === ServicesAutomationPolicy::ENGINE_V2 ? 'services_context' : 'guided_scheduling';
            $old = (array) ($metadata[$key] ?? []);
            abort_if(data_get($metadata, 'guided_scheduling.group.status') === 'booking_pending', 409, 'group_booking_reconciliation_pending');
            abort_unless((int) $data['expected_version'] === (int) ($old['version'] ?? 0), 409, 'stale_context');
            if ($engine === ServicesAutomationPolicy::ENGINE_V2) {
                abort_unless($automation->enabled($locked), 403);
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
                if ($mode === 'restart') {
                    $state = array_intersect_key($state, array_flip([
                        'version', 'generation', 'workflow_id', 'workflow_version', 'schema_version', 'instance_id',
                        'integration_application_id', 'organization_id', 'conversation_id', 'customer', 'appointment',
                    ]));
                }
                $state['stage'] = $mode === 'continue' && isset($state['pending_offer']) ? 'confirm' : 'home';
                if (! isset($state['pending_offer'])) {
                    unset($state['offer']);
                }
            } else {
                abort_unless($automation->traditionalEnabled($locked), 403);
                $updatedAt = isset($old['updated_at']) ? Carbon::parse($old['updated_at']) : null;
                $canContinue = $old !== [] && ($old['stage'] ?? 'idle') !== 'idle'
                    && ! ($old['handoff'] ?? false) && $updatedAt?->copy()->addMinutes(30)->isFuture();
                // A generic "Automatizar" action may still request continue after a human handoff.
                // Human precedence invalidates that context, so resume safely from the beginning
                // instead of leaving the conversation permanently blocked by the handoff flag.
                if ($mode === 'continue' && ($old['handoff'] ?? false)) {
                    $mode = 'restart';
                }
                abort_if($mode === 'continue' && ! $canContinue, 409, 'context_expired');
                $state = $mode === 'continue' ? $old : array_intersect_key($old, array_flip([
                    'version', 'generation', 'last_message_id', 'appointment_id',
                ]));
                $state['stage'] = $mode === 'continue' ? (string) ($old['stage'] ?? 'idle') : 'idle';
            }
            $state['version'] = (int) ($old['version'] ?? 0) + 1;
            $state['generation'] = (int) ($old['generation'] ?? 0) + 1;
            $state['handoff'] = false;
            $state['resumed_at'] = now()->toISOString();
            $state['resume_mode'] = $mode;
            $state['expires_at'] = now()->addMinutes(30)->toISOString();
            $metadata[$key] = $state;
            $locked->forceFill([
                'metadata' => $metadata, 'requires_human' => false, 'bot_enabled' => true,
                'assigned_user_id' => null, 'assigned_at' => null, 'status' => 'waiting',
            ])->save();
            ConversationEvent::create([
                'organization_id' => $locked->organization_id, 'conversation_id' => $locked->id,
                'user_id' => $user->id, 'event_type' => 'conversation.automation_resumed',
                'metadata' => ['context_version' => $state['version'], 'generation' => $state['generation'],
                    'engine' => $engine, 'mode' => $mode],
            ]);

            return response()->json($this->automationPayload($locked->fresh(), $automation) + [
                'status' => 'automation_resumed', 'engine' => $engine, 'mode' => $mode,
            ]);
        }, 3);
    }

    public function reopen(Request $request, Conversation $conversation, ConversationPermissionService $permissions, ConversationHandoffService $handoff, ServicesAutomationPolicy $automation): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:human,automatic'],
            'expected_version' => ['nullable', 'integer', 'min:0'],
        ]);
        $user = $request->user();
        abort_unless($user && (int) $user->organization_id === (int) $conversation->organization_id
            && $permissions->canReopen($user, $conversation), 403);

        return DB::transaction(function () use ($conversation, $data, $user, $handoff, $automation): JsonResponse {
            $locked = Conversation::query()->where('organization_id', $user->organization_id)
                ->lockForUpdate()->findOrFail($conversation->id);
            abort_unless($locked->status === 'closed', 409, 'conversation_not_closed');
            $engine = $automation->engine($locked);
            $contextKey = $engine === ServicesAutomationPolicy::ENGINE_V2 ? 'services_context' : 'guided_scheduling';
            $metadata = $locked->metadata ?? [];
            $old = (array) ($metadata[$contextKey] ?? []);
            abort_if($data['mode'] === 'automatic' && data_get($metadata, 'guided_scheduling.group.status') === 'booking_pending', 409, 'group_booking_reconciliation_pending');
            if (isset($data['expected_version'])) {
                abort_unless((int) $data['expected_version'] === (int) ($old['version'] ?? 0), 409, 'stale_context');
            }

            if ($data['mode'] === 'human') {
                $locked->forceFill([
                    'status' => 'open', 'closed_by' => null, 'closed_at' => null,
                    'assigned_user_id' => $user->id, 'assigned_at' => now(),
                    'requires_human' => true, 'bot_enabled' => false,
                ])->save();
                $event = $locked->events()->create([
                    'organization_id' => $locked->organization_id,
                    'department_id' => $locked->current_department_id,
                    'user_id' => $user->id,
                    'event_type' => 'conversation.assigned',
                    'description' => 'Atendimento reaberto para atendimento humano pelo aplicativo.',
                    'to_user_id' => $user->id,
                    'metadata' => ['source' => 'mobile_reopen'],
                ]);
                $handoff->recordHumanTakeover($locked, $user, 'mobile_reopen', $event);

                return response()->json($this->automationPayload($locked->fresh(), $automation) + [
                    'status' => 'reopened', 'mode' => 'human', 'engine' => $engine,
                ]);
            }

            abort_unless($automation->enabledForConversation($locked), 403, 'automation_unavailable');
            if ($engine === ServicesAutomationPolicy::ENGINE_V2) {
                $configuration = $automation->configuration($locked);
                $state = array_intersect_key($old, array_flip(['version', 'generation', 'schema_version', 'customer', 'appointment']));
                $state += [
                    'schema_version' => 1,
                    'workflow_id' => $configuration['workflow_id'],
                    'workflow_version' => $configuration['workflow_version'],
                    'integration_application_id' => $configuration['integration_application_id'],
                    'instance_id' => $locked->whatsapp_instance_id,
                    'organization_id' => $locked->organization_id,
                    'conversation_id' => $locked->id,
                ];
                $state['stage'] = 'home';
            } else {
                $state = array_intersect_key($old, array_flip(['version', 'generation', 'last_message_id', 'appointment_id']));
                $state['stage'] = 'idle';
            }
            $state['version'] = (int) ($old['version'] ?? 0) + 1;
            $state['generation'] = (int) ($old['generation'] ?? 0) + 1;
            $state['handoff'] = false;
            $state['resumed_at'] = now()->toISOString();
            $state['resume_mode'] = 'restart';
            $state['expires_at'] = now()->addMinutes(30)->toISOString();
            $metadata[$contextKey] = $state;
            $locked->forceFill([
                'status' => 'waiting', 'closed_by' => null, 'closed_at' => null,
                'assigned_user_id' => null, 'assigned_at' => null,
                'requires_human' => false, 'bot_enabled' => true, 'metadata' => $metadata,
            ])->save();
            $event = $locked->events()->create([
                'organization_id' => $locked->organization_id,
                'department_id' => $locked->current_department_id,
                'user_id' => $user->id,
                'event_type' => 'conversation.reopened',
                'description' => 'Atendimento reaberto e devolvido à automação pelo aplicativo.',
                'metadata' => ['source' => 'mobile_reopen', 'engine' => $engine, 'mode' => 'automatic'],
            ]);
            $handoff->recordAutomationResumed($locked, 'mobile_reopen_automatic', $event);

            return response()->json($this->automationPayload($locked->fresh(), $automation) + [
                'status' => 'reopened', 'mode' => 'automatic', 'engine' => $engine,
            ]);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function automationPayload(Conversation $conversation, ?ServicesAutomationPolicy $automation = null): array
    {
        $engine = $automation?->engine($conversation) ?? ServicesAutomationPolicy::ENGINE_V2;
        $contextKey = $engine === ServicesAutomationPolicy::ENGINE_V2 ? 'services_context' : 'guided_scheduling';
        $context = (array) data_get($conversation->metadata, $contextKey, []);

        return [
            'conversation_id' => $conversation->id,
            'assigned_user_id' => $conversation->assigned_user_id,
            'automation' => [
                'version' => (int) ($context['version'] ?? 0),
                'generation' => (int) ($context['generation'] ?? 0),
                'paused' => (bool) $conversation->requires_human || $conversation->assigned_user_id !== null,
                'enabled' => (bool) $conversation->bot_enabled,
                'engine' => $engine,
                'can_continue' => ($context['stage'] ?? 'idle') !== 'idle' && ! ($context['handoff'] ?? false),
            ],
        ];
    }
}
