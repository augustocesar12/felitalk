<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\GuidedAudioInput;
use App\Services\Scheduling\GuidedCatalogSuggestions;
use App\Services\Scheduling\GuidedGroupSemantics;
use App\Services\Scheduling\SchedulingIntegrationException;
use App\Services\Scheduling\ServicesAutomationPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Read-only contract used to validate the structured scheduling interpreter in
 * shadow mode. It never sends a message or mutates scheduling state.
 */
final class GuidedSchedulingInterpretationController extends Controller
{
    private const STAGES = ['idle', 'home', 'service', 'professional', 'date', 'date_alternative', 'slot', 'confirm', 'resume', 'group_intake'];

    public function __construct(private readonly ServicesAutomationPolicy $automation) {}

    public function context(Request $request, int $conversation): JsonResponse
    {
        $app = $this->authorizedApplication($request);
        $conversation = Conversation::query()
            ->with(['organization', 'whatsappInstance'])
            ->where('organization_id', $app->organization_id)
            ->findOrFail($conversation);
        $state = $this->state($conversation);
        $stage = in_array($state['stage'] ?? null, self::STAGES, true)
            ? (string) $state['stage']
            : 'idle';
        $automationBlockReason = $this->automation->blockReason($conversation, $app);
        $shadowBlockReason = $this->automation->shadowBlockReason($conversation, $app);

        $catalogEnabled = $shadowBlockReason === null
            && $this->automation->engine($conversation) === ServicesAutomationPolicy::ENGINE_TRADITIONAL
            && GuidedCatalogSuggestions::enabled((array) $conversation->organization->settings)
            && (in_array($stage, ['idle', 'home', 'service'], true)
                || ($stage === 'group_intake' && data_get($state, 'group.status') === 'collecting'
                    && data_get($state, 'group.step') === 'service'));
        $catalog = [];
        if ($catalogEnabled) {
            try {
                $response = app(ErproSchedulingClient::class)->getForAutomation($conversation->organization, 'services');
                $catalog = GuidedCatalogSuggestions::context((array) ($response['data'] ?? []));
            } catch (SchedulingIntegrationException $exception) {
                // Context remains usable by deterministic rules if the catalog is unavailable.
                Log::warning('guided_scheduling.ai_catalog_unavailable', ['organization_id' => $conversation->organization_id]);
            }
        }

        return response()->json([
            'schema_version' => 1,
            'ai_catalog_enabled' => $catalogEnabled && $catalog !== [],
            'service_catalog' => $catalog,
            'group_step' => $stage === 'group_intake' ? $this->boundedString(data_get($state, 'group.step')) : null,
            'organization_id' => (int) $conversation->organization_id,
            'conversation_id' => (int) $conversation->id,
            'context_version' => max(0, (int) ($state['version'] ?? 0)),
            'generation' => max(0, (int) ($state['generation'] ?? 0)),
            'stage' => $stage,
            'timezone' => $conversation->organization->timezone ?: 'America/Sao_Paulo',
            'automation_allowed' => $automationBlockReason === null,
            'automation_block_reason' => $automationBlockReason,
            'shadow_interpretation_allowed' => $shadowBlockReason === null,
            'shadow_block_reason' => $shadowBlockReason,
            'service' => $this->selectionName($state['service'] ?? null),
            'professional' => $this->selectionName($state['professional'] ?? null),
            'requested_date' => $this->boundedString($state['requested_date'] ?? $state['date'] ?? null),
            'requested_period' => $this->boundedString($state['requested_period'] ?? null),
            'pending_offer_id' => $this->boundedString(
                data_get($state, 'pending_offer.id', data_get($state, 'offer.id'))
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $app = $this->authorizedApplication($request);
        $data = $request->validate([
            'schema_version' => ['required', 'integer', Rule::in([1])],
            'event_id' => ['required', 'string', 'max:100'],
            'organization_id' => ['required', 'integer'],
            'conversation_id' => ['required', 'integer'],
            'message_id' => ['required', 'integer'],
            'execution_id' => ['nullable', 'string', 'max:100'],
            'expected_context_version' => ['required', 'integer', 'min:0'],
            'interpretation' => ['required', 'array'],
            'interpretation.schema_version' => ['required', 'integer', Rule::in([1])],
            'interpretation.intent' => ['required', 'string', Rule::in([
                'unknown', 'greeting', 'scheduling', 'continuation', 'appointments', 'catalog',
                'reschedule', 'cancel', 'human',
            ])],
            'interpretation.source' => ['required', 'string', Rule::in(['rules', 'ai', 'rules_and_ai'])],
            'interpretation.confidence' => ['required', 'numeric', 'between:0,1'],
            'interpretation.entities' => ['required', 'array'],
            'interpretation.entities.service_query' => ['nullable', 'string', 'max:250'],
            'interpretation.entities.professional_query' => ['nullable', 'string', 'max:250'],
            'interpretation.entities.professional_preference' => ['nullable', 'string', Rule::in([
                'required', 'flexible', 'unspecified', 'excluded', 'any', 'named',
            ])],
            'interpretation.entities.date' => ['nullable', 'date_format:Y-m-d'],
            'interpretation.entities.date_expression' => ['nullable', 'string', 'max:100'],
            'interpretation.entities.date_reason' => ['nullable', 'string', 'max:100'],
            'interpretation.entities.period' => ['nullable', 'string', Rule::in(['morning', 'afternoon', 'evening'])],
            'interpretation.entities.clear_period' => ['nullable', 'boolean'],
            'interpretation.entities.time' => ['nullable', 'date_format:H:i'],
            'interpretation.entities.time_relation' => ['nullable', 'string', Rule::in(['before', 'after', 'exact'])],
            'interpretation.entities.option_index' => ['nullable', 'integer', 'min:1', 'max:100'],
            'interpretation.entities.temporal_alternatives' => ['nullable', 'array', 'max:3'],
            'interpretation.entities.temporal_alternatives.*.date' => ['required', 'date_format:Y-m-d'],
            'interpretation.entities.temporal_alternatives.*.date_expression' => ['required', 'string', 'max:100'],
            'interpretation.entities.temporal_alternatives.*.period' => ['nullable', 'string', Rule::in(['morning', 'afternoon', 'evening'])],
            'interpretation.entities.temporal_alternatives.*.time' => ['nullable', 'date_format:H:i'],
            'interpretation.entities.temporal_alternatives.*.time_relation' => ['nullable', 'string', Rule::in(['before', 'after', 'exact'])],
            'interpretation.confirmation_candidate' => ['required', 'boolean'],
            'interpretation.requires_clarification' => ['required', 'boolean'],
            'interpretation.ambiguities' => ['present', 'array', 'max:20'],
            'interpretation.ambiguities.*' => ['string', 'max:100'],
            'interpretation.reference_date' => ['required', 'date_format:Y-m-d'],
            'interpretation.timezone' => ['required', 'timezone:all'],
            ...GuidedCatalogSuggestions::rules(),
            ...GuidedGroupSemantics::rules(),
        ]);
        abort_unless((int) $data['organization_id'] === (int) $app->organization_id, 403);
        abort_if(filled($request->header('Idempotency-Key'))
            && ! hash_equals((string) $data['event_id'], (string) $request->header('Idempotency-Key')),
            422, 'idempotency_key_mismatch');

        $result = DB::transaction(function () use ($data, $app) {
            $conversation = Conversation::query()
                ->with(['organization', 'whatsappInstance'])
                ->where('organization_id', $app->organization_id)
                ->lockForUpdate()
                ->findOrFail($data['conversation_id']);
            $message = ConversationMessage::query()
                ->where('organization_id', $app->organization_id)
                ->where('conversation_id', $conversation->id)
                ->findOrFail($data['message_id']);
            $input = app(GuidedAudioInput::class);
            abort_unless($input->text($message) !== null, 422, 'semantic_input_unavailable');
            if ($message->message_type === 'audio' && ! $input->isCurrent($message)) {
                return response()->json(['schema_version' => 1, 'event_id' => $data['event_id'],
                    'processed' => false, 'status' => 'ignored', 'reason' => 'stale_audio']);
            }

            $state = $this->state($conversation);
            $version = max(0, (int) ($state['version'] ?? 0));
            $stage = in_array($state['stage'] ?? null, self::STAGES, true)
                ? (string) $state['stage']
                : 'idle';
            if ((int) $data['expected_context_version'] !== $version) {
                return response()->json([
                    'schema_version' => 1,
                    'event_id' => $data['event_id'],
                    'processed' => false,
                    'status' => 'conflict',
                    'reason' => 'stale_context',
                    'stage' => $stage,
                    'context_version' => $version,
                ], 409);
            }
            if ($message->id <= (int) ($state['last_message_id'] ?? 0)) {
                return response()->json([
                    'schema_version' => 1,
                    'event_id' => $data['event_id'],
                    'processed' => false,
                    'status' => 'duplicate_event',
                    'reason' => 'duplicate_event',
                    'stage' => $stage,
                    'context_version' => $version,
                ]);
            }
            if ($reason = $this->automation->shadowBlockReason($conversation, $app)) {
                return response()->json([
                    'schema_version' => 1,
                    'event_id' => $data['event_id'],
                    'processed' => false,
                    'status' => 'blocked',
                    'block_reason' => $reason,
                    'stage' => $stage,
                    'context_version' => $version,
                ]);
            }

            $proposal = data_get($data, 'interpretation.group_semantics');
            if ($proposal !== null) {
                abort_unless(app(GuidedGroupSemantics::class)->supported($proposal, (string) $input->text($message)), 422, 'unsupported_group_evidence');
            }

            Log::info('guided_scheduling.shadow_interpretation_validated', [
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'event_id' => $data['event_id'],
                'execution_id' => $data['execution_id'] ?? null,
                'intent' => data_get($data, 'interpretation.intent'),
                'source' => data_get($data, 'interpretation.source'),
                'context_version' => $version,
            ]);

            return response()->json([
                'schema_version' => 1,
                'event_id' => $data['event_id'],
                'processed' => false,
                'status' => 'shadow_validated',
                'stage' => $stage,
                'context_version' => $version,
                'reply_message_id' => null,
            ]);
        }, 3);

        return $result;
    }

    private function authorizedApplication(Request $request)
    {
        $app = $request->attributes->get('integration_application');
        abort_unless(in_array('messages:send', $app->permissions ?? [], true), 403);
        abort_unless($app->organization->hasFeature('conversations'), 403);

        return $app;
    }

    private function state(Conversation $conversation): array
    {
        $key = $this->automation->engine($conversation) === ServicesAutomationPolicy::ENGINE_V2
            ? 'services_context'
            : 'guided_scheduling';

        return (array) data_get($conversation->metadata, $key, []);
    }

    private function selectionName(mixed $value): ?string
    {
        return $this->boundedString(is_array($value) ? ($value['name'] ?? null) : $value);
    }

    private function boundedString(mixed $value): ?string
    {
        return is_scalar($value) && filled((string) $value)
            ? mb_substr((string) $value, 0, 250)
            : null;
    }
}
