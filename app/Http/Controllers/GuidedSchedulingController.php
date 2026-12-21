<?php

namespace App\Http\Controllers;

use App\Jobs\ConfirmGuidedGroupBooking;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ExternalReference;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\GuidedAudioInput;
use App\Services\Scheduling\GuidedCatalogSuggestions;
use App\Services\Scheduling\GuidedGroupCustomerFlow;
use App\Services\Scheduling\GuidedGroupIntake;
use App\Services\Scheduling\GuidedGroupSemantics;
use App\Services\Scheduling\GuidedMessageInterpreter;
use App\Services\Scheduling\GuidedSchedulingConsultation;
use App\Services\Scheduling\SchedulingIntegrationException;
use App\Services\Scheduling\ServicesAutomationPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** One tenant-scoped n8n event advances one conversation turn. */
final class GuidedSchedulingController extends Controller
{
    public function __construct(
        private readonly ErproSchedulingClient $erpro,
        private readonly OutboundIntentService $outbound,
        private readonly GuidedMessageInterpreter $interpreter,
        private readonly ServicesAutomationPolicy $automation,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $app = $request->attributes->get('integration_application');
        abort_unless(in_array('messages:send', $app->permissions ?? [], true), 403);
        abort_unless($app->organization->hasFeature('conversations'), 403);
        $data = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'message_id' => ['required', 'integer'],
            'event_id' => ['nullable', 'string', 'max:100'],
            'organization_id' => ['nullable', 'integer'],
            'execution_id' => ['nullable', 'string', 'max:100'],
            'interpretation' => ['nullable', 'array'],
            'interpretation.schema_version' => ['required_with:interpretation', 'integer', Rule::in([1])],
            'interpretation.intent' => ['required_with:interpretation', 'string', Rule::in([
                'unknown', 'greeting', 'scheduling', 'continuation', 'appointments', 'catalog',
                'reschedule', 'cancel', 'human',
            ])],
            'interpretation.entities' => ['required_with:interpretation', 'array'],
            'interpretation.entities.service_query' => ['nullable', 'string', 'max:250'],
            'interpretation.entities.professional_query' => ['nullable', 'string', 'max:250'],
            'interpretation.entities.professional_preference' => ['nullable', 'string', Rule::in([
                'required', 'flexible', 'unspecified', 'excluded', 'any', 'named',
            ])],
            'interpretation.entities.date' => ['nullable', 'date_format:Y-m-d'],
            'interpretation.entities.period' => ['nullable', 'string', Rule::in(['morning', 'afternoon', 'evening'])],
            'interpretation.entities.time' => ['nullable', 'date_format:H:i'],
            'interpretation.entities.time_relation' => ['nullable', 'string', Rule::in(['before', 'after', 'exact'])],
            'interpretation.entities.option_index' => ['nullable', 'integer', 'min:1', 'max:100'],
            'interpretation.entities.temporal_alternatives' => ['nullable', 'array', 'max:3'],
            'interpretation.entities.temporal_alternatives.*.date' => ['required', 'date_format:Y-m-d'],
            'interpretation.entities.temporal_alternatives.*.date_expression' => ['required', 'string', 'max:100'],
            'interpretation.entities.temporal_alternatives.*.period' => ['nullable', 'string', Rule::in(['morning', 'afternoon', 'evening'])],
            'interpretation.entities.temporal_alternatives.*.time' => ['nullable', 'date_format:H:i'],
            'interpretation.entities.temporal_alternatives.*.time_relation' => ['nullable', 'string', Rule::in(['before', 'after', 'exact'])],
            'expected_context_version' => ['nullable', 'integer', 'min:0'],
            'interpretation.requires_clarification' => ['nullable', 'boolean'],
            ...GuidedCatalogSuggestions::rules(),
            ...GuidedGroupSemantics::rules(),
        ]);
        abort_if(isset($data['organization_id']) && (int) $data['organization_id'] !== (int) $app->organization_id, 403);
        abort_if(filled($data['event_id'] ?? null) && filled($request->header('Idempotency-Key'))
            && ! hash_equals((string) $data['event_id'], (string) $request->header('Idempotency-Key')), 422, 'idempotency_key_mismatch');
        $conversation = Conversation::query()->where('organization_id', $app->organization_id)
            ->findOrFail($data['conversation_id']);
        $message = ConversationMessage::query()->where('organization_id', $app->organization_id)
            ->where('conversation_id', $conversation->id)->findOrFail($data['message_id']);
        abort_unless($message->direction === 'inbound' && in_array($message->message_type, ['text', 'audio'], true), 422);
        abort_unless($conversation->contact_id !== null && $conversation->origin !== 'internal_portal', 422);

        $result = DB::transaction(function () use ($conversation, $message, $app, $data) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $state = (array) data_get($conversation->metadata, 'guided_scheduling', []);
            $contextVersion = max(0, (int) ($state['version'] ?? 0));
            if (data_get($state, 'group.status') === 'booking_pending') {
                return ['status' => 'blocked', 'processed' => false, 'block_reason' => 'group_booking_reconciliation_pending',
                    'event_id' => $data['event_id'] ?? null];
            }
            if ($message->id <= (int) ($state['last_message_id'] ?? 0)) {
                return ['status' => 'duplicate_event', 'processed' => false, 'block_reason' => 'duplicate_event',
                    'stage' => $state['stage'] ?? 'idle', 'event_id' => $data['event_id'] ?? null];
            }
            if (request()->routeIs('shared-guided.events')) {
                abort_unless((int) $data['expected_context_version'] === $contextVersion, 409, 'stale_context');
            }
            $stage = (string) ($state['stage'] ?? 'idle');
            if ($this->automation->engine($conversation) !== ServicesAutomationPolicy::ENGINE_TRADITIONAL) {
                return ['status' => 'blocked', 'processed' => false, 'block_reason' => 'automation_engine_mismatch',
                    'event_id' => $data['event_id'] ?? null];
            }
            if ($reason = $this->automation->blockReason($conversation, $app)) {
                return ['status' => 'blocked', 'processed' => false, 'block_reason' => $reason,
                    'event_id' => $data['event_id'] ?? null];
            }

            $input = app(GuidedAudioInput::class);
            if ($message->message_type === 'audio' && ! $input->isCurrent($message)) {
                return ['status' => 'ignored', 'processed' => false, 'block_reason' => 'stale_audio',
                    'event_id' => $data['event_id'] ?? null];
            }
            $semanticText = $input->text($message);
            abort_if($semanticText === null, 422, 'semantic_input_unavailable');
            $body = Str::lower(trim($semanticText));
            $body = preg_replace('/\s+/', ' ', $body);
            if ($buttonAction = $this->guidedButtonAction(
                data_get($message->payload, 'interactive_reply.id'),
                $stage,
                $contextVersion,
            )) {
                $body = $buttonAction;
            }
            $interpretation = (array) ($data['interpretation'] ?? []);
            $structuredIntent = data_get($interpretation, 'intent');
            $structuredScheduling = in_array($structuredIntent, ['scheduling', 'continuation'], true);
            $structuredEntities = (array) data_get($interpretation, 'entities', []);
            $temporalAlternatives = array_values((array) ($structuredEntities['temporal_alternatives'] ?? []));
            $greeting = $this->interpreter->isGreeting($body);
            $human = $structuredIntent === 'human'
                || in_array($body, ['atendente', 'humano', 'falar com atendente', 'falar com a equipe'], true);
            if (isset($state['updated_at']) && Carbon::parse($state['updated_at'])->addMinutes(30)->lt($message->created_at)) {
                $state = ['stage' => 'idle'];
                $stage = 'idle';
            }
            if ($stage === 'home') {
                $body = match ($body) {
                    '1' => 'agendar', '2' => 'meus agendamentos', '3' => 'servicos e valores', '4' => 'atendente',
                    default => $body,
                };
                $human = $human || $body === 'atendente';
                if ($this->interpreter->isSchedulingRequest($body) && $body !== 'meus agendamentos') {
                    $stage = 'idle';
                }
            }
            if ($stage === 'resume') {
                if (in_array($body, ['1', 'continuar'], true)) {
                    $state = (array) ($state['resume_state'] ?? ['stage' => 'idle']);
                    $stage = $state['stage'] ?? 'idle';
                    $body = '__resume__';
                } elseif (in_array($body, ['2', 'comecar novamente', 'começar novamente'], true)) {
                    $state = ['stage' => 'idle'];
                    $stage = 'idle';
                    $body = 'agendar';
                } elseif ($body === '3') {
                    $human = true;
                }
            }
            $consult = $structuredIntent === 'appointments'
                || in_array($body, ['meus agendamentos', 'ver agendamento', 'ver meus agendamentos'], true);
            $catalog = $structuredIntent === 'catalog'
                || in_array($body, ['servicos e valores', 'serviços e valores'], true);
            if ($stage === 'idle' && ! $greeting && ! $human && ! $consult && ! $catalog
                && ! $structuredScheduling && ! $this->interpreter->isSchedulingRequest($body)) {
                return ['status' => 'ignored', 'processed' => false, 'block_reason' => 'not_scheduling',
                    'event_id' => $data['event_id'] ?? null];
            }
            $catalogIds = GuidedCatalogSuggestions::enabled((array) $conversation->organization->settings)
                && isset($data['expected_context_version']) && (int) $data['expected_context_version'] === $contextVersion
                && $structuredScheduling && ! $human && ! $consult && ! $catalog
                && ! filled(data_get($message->payload, 'interactive_reply.id'))
                && ($structuredEntities['option_index'] ?? null) === null
                && ($interpretation['requires_clarification'] ?? false) !== true
                ? ($structuredEntities['catalog_service_ids'] ?? []) : [];
            $handoffAfterReply = false;
            $groupIntake = app(GuidedGroupIntake::class);
            $groupEnabled = data_get($conversation->organization->settings, 'services_automation.group_intake_enabled') === true;
            $singleOnly = data_get($conversation->organization->settings, 'services_automation.individual_only_v1_enabled') === true;
            $newGroup = null;
            $proposal = data_get($interpretation, 'group_semantics');
            $semanticGroupEnabled = ! $singleOnly && $groupEnabled && data_get($conversation->organization->settings, 'services_automation.group_semantic_v2_enabled') === true;
            $semanticReview = false;
            if ($semanticGroupEnabled && $proposal !== null && ! $human && ! $consult && ! $catalog
                && in_array($stage, ['idle', 'home'], true) && $structuredIntent === 'scheduling') {
                abort_unless(isset($data['expected_context_version']) && (int) $data['expected_context_version'] === $contextVersion, 409, 'stale_context');
                if (($interpretation['requires_clarification'] ?? false) !== true && app(GuidedGroupSemantics::class)->supported($proposal, $semanticText)) {
                    $newGroup = $groupIntake->startStructured($proposal, $semanticText, $this->options($conversation, 'services'), (int) $message->id);
                }
                $semanticReview = $newGroup === null;
            }
            if ($newGroup === null && ! $semanticReview && $groupEnabled && ! $human && ! $consult && ! $catalog && in_array($stage, ['idle', 'home'], true)
                && ! $singleOnly && $groupIntake->candidate($semanticText)) {
                $newGroup = $groupIntake->start($semanticText, $this->options($conversation, 'services'), (int) $message->id);
            }
            $consultation = app(GuidedSchedulingConsultation::class);
            $aiCatalogQuestion = GuidedCatalogSuggestions::enabled((array) $conversation->organization->settings)
                && $structuredIntent === 'catalog' && in_array($stage, ['service', 'professional', 'date', 'date_alternative', 'slot', 'confirm', 'resume', 'group_intake'], true)
                && ($stage !== GuidedGroupIntake::STAGE || data_get($state, 'group.status') === 'collecting');
            $multipleRequest = $singleOnly && in_array($stage, ['idle', 'home'], true)
                && ! $human && ! $consult && ! $catalog
                && ($groupIntake->explicitGroup($semanticText)
                    || (isset($data['expected_context_version']) && (int) $data['expected_context_version'] === $contextVersion
                        && $structuredIntent === 'scheduling' && count((array) data_get($proposal, 'requests', [])) > 1));
            if ($multipleRequest) {
                $state = ['stage' => 'idle'];
                $reply = 'No momento, consigo agendar uma pessoa por vez. Envie um novo pedido para a primeira pessoa. Nenhum horário foi reservado.';
            } elseif (! $human && ! $consult && ($stage !== GuidedGroupIntake::STAGE || $groupEnabled)
                && ($consultation->supports($state, $semanticText) || $aiCatalogQuestion)
                && ! filled(data_get($message->payload, 'interactive_reply.id'))) {
                try {
                    $reply = $consultation->answer($state, $semanticText, $this->options($conversation, 'services'));
                } catch (HttpException $exception) {
                    $reply = 'Não consegui consultar os valores agora. Suas escolhas continuam preservadas.';
                }
                $reply .= "\n\n".$this->resumeAfterConsultation($state);
            } elseif ($stage === GuidedGroupIntake::STAGE && data_get($state, 'group.status') === 'customer_offer') {
                abort_unless($message->sender_type === 'contact' && $input->isCurrent($message), 409, 'stale_group_confirmation');
                $turn = app(GuidedGroupCustomerFlow::class)->advance($conversation, $state, $human ? 'ATENDENTE' : $semanticText, (int) $message->id);
                $reply = $turn['reply'];
                $handoffAfterReply = $turn['handoff'];
                if ($turn['dispatch'] ?? false) {
                    ConfirmGuidedGroupBooking::dispatch((int) $conversation->organization_id, (int) $conversation->id, $state['group']['booking_attempt']['key'])->afterCommit();
                }
            } elseif ($stage === GuidedGroupIntake::STAGE && ($human || ! $groupEnabled)) {
                $state['group']['status'] = 'awaiting_human';
                $handoffAfterReply = true;
                $reply = 'Vou encaminhar sua solicitação à equipe, preservando as informações já coletadas.';
            } elseif ($stage === GuidedGroupIntake::STAGE) {
                $receivedAt = CarbonImmutable::parse($message->created_at)->setTimezone($conversation->organization->timezone ?: 'America/Sao_Paulo');
                $suggestions = [];
                $activeRequest = data_get($state, 'group.active_index');
                if (data_get($state, 'group.step') === 'service'
                    && data_get($state, 'group.requests.'.$activeRequest.'.ai_catalog_suggested') === true
                    && in_array(trim(Str::ascii($body), '!.?'), ['sim', 'isso', 'confirmo', 'pode ser'], true)) {
                    $entry = &$state['group']['requests'][$activeRequest];
                    $entry['suggested_services'] = GuidedCatalogSuggestions::resolve(
                        $this->options($conversation, 'services'), array_map('strval', array_column($entry['suggested_services'], 'id'))
                    );
                    unset($entry);
                }
                if ($catalogIds !== [] && data_get($state, 'group.status') === 'collecting'
                    && data_get($state, 'group.step') === 'service') {
                    $suggestions = GuidedCatalogSuggestions::resolve($this->options($conversation, 'services'), $catalogIds);
                }
                $turn = filled(data_get($message->payload, 'interactive_reply.id'))
                    ? $groupIntake->prompt($state)
                    : $groupIntake->advance($state, $semanticText, $receivedAt, $suggestions);
                $reply = $turn['reply'];
                $handoffAfterReply = $turn['handoff'];
            } elseif (! $human && ! $consult && ! $catalog && $newGroup === null
                && ($semanticReview || $groupIntake->explicitGroup($semanticText)
                    || count((array) data_get($proposal, 'requests', [])) > 1)) {
                $state = ['stage' => 'idle', 'group_review' => [
                    'source_message_id' => $message->id,
                    'source_text' => mb_substr($semanticText, 0, 1000),
                    'previous_state' => $state,
                ]];
                $handoffAfterReply = true;
                $reply = 'Entendi que há mais de uma solicitação. Vou encaminhar à equipe para organizar cada atendimento corretamente. Nenhum novo horário foi confirmado.';
            } elseif ($newGroup !== null) {
                $conversation->requires_human = false;
                $conversation->bot_enabled = true;
                $state = $newGroup;
                $state['group']['collect_beneficiary_names'] = data_get($conversation->organization->settings, 'services_automation.group_beneficiary_names_enabled') === true;
                $state['group']['dynamic_edits_enabled'] = data_get($conversation->organization->settings, 'services_automation.group_dynamic_edits_enabled') === true;
                $state['group']['collect_relationship'] = GuidedGroupCustomerFlow::enabled($conversation);
                $reply = $groupIntake->prompt($state)['reply'];
            } elseif ($human) {
                $state = ['stage' => 'idle', 'handoff' => true];
                $handoffAfterReply = true;
                $reply = "👤 *Atendimento humano solicitado*\n\nVou chamar uma pessoa da nossa equipe para continuar seu atendimento.";
            } elseif ($greeting && ! in_array($stage, ['idle', 'home'], true)) {
                if ($stage !== 'resume') {
                    $state = ['stage' => 'resume', 'resume_state' => $state];
                }
                $reply = "👋 *Olá!*\n\nVocê tem um agendamento em andamento. Como deseja continuar?"
                    ."\n\n*1.* Continuar\n*2.* Começar novamente\n*3.* Falar com a equipe";
            } elseif ($greeting || $consult || $catalog || $stage === 'home') {
                $conversation->requires_human = false;
                $conversation->bot_enabled = true;
                $state = ['stage' => 'home'];
                if ($catalog) {
                    $lines = array_map(fn (array $service) => '• *'.$service['name'].'*'.(isset($service['price'])
                        ? ' — R$ '.number_format((float) $service['price'], 2, ',', '.') : ' — valor a consultar'), $this->options($conversation, 'services'));
                    $reply = $lines ? "✂️ *Serviços e valores*\n\n".implode("\n", $lines)
                        : "⚠️ *Serviços indisponíveis*\n\nNão encontrei serviços disponíveis agora. A equipe pode ajudar.";
                } else {
                    $reply = $this->reception($conversation, $consult);
                }
                $reply .= $this->homeMenu();
            } elseif (in_array($body, ['cancelar', 'sair'], true) && $stage !== 'idle') {
                $conversation->bot_enabled = false;
                $conversation->requires_human = true;
                $state = ['stage' => 'idle'];
                $reply = "❌ *Agendamento interrompido*\n\nTudo bem. Quando quiser começar novamente, escreva *AGENDAR*.";
            } elseif ($stage === 'idle' && count($temporalAlternatives) > 1) {
                $services = $this->options($conversation, 'services');
                $service = $this->interpreter->service($semanticText, $services);
                $state = [
                    'service_request' => mb_substr($semanticText, 0, 250),
                    'service_query' => $structuredEntities['service_query'] ?? null,
                    'professional_query' => $structuredEntities['professional_query'] ?? null,
                    'professional_preference' => $structuredEntities['professional_preference'] ?? 'unspecified',
                    'temporal_alternatives' => $temporalAlternatives,
                ];
                if ($service) {
                    $state['service'] = $service;
                    $reply = $this->offerAlternativeSlots($conversation, $state, 0);
                } else {
                    $state['stage'] = 'service';
                    $state['services'] = $services;
                    $reply = $this->catalogMenu($services, $catalogIds);
                }
            } elseif ($stage === 'date_alternative') {
                $optionIndex = $structuredEntities['option_index'] ?? filter_var($body, FILTER_VALIDATE_INT);
                $alternatives = array_values((array) ($state['temporal_alternatives'] ?? []));
                $selected = is_int($optionIndex) && $optionIndex >= 1 && $optionIndex <= count($alternatives)
                    ? $alternatives[$optionIndex - 1]
                    : null;
                if (! $selected) {
                    $reply = $this->temporalAlternativesMenu($alternatives, $state['service_query'] ?? null);
                } else {
                    $services = $this->options($conversation, 'services');
                    $service = $this->interpreter->service((string) ($state['service_request'] ?? ''), $services);
                    $preferences = [
                        'requested_date' => $selected['date'],
                        'requested_period' => $selected['period'] ?? null,
                        'requested_time' => $selected['time'] ?? null,
                        'requested_time_relation' => $selected['time_relation'] ?? null,
                    ];
                    if ($service) {
                        $professionals = $this->options($conversation, 'professionals', ['service_id' => $service['id']]);
                        $state = array_merge($preferences, [
                            'stage' => 'professional',
                            'service' => $service,
                            'professionals' => $professionals,
                        ]);
                        $reply = $this->menu('Perfeito. Com qual profissional?', $professionals);
                    } else {
                        $state = array_merge($preferences, ['stage' => 'service', 'services' => $services]);
                        $reply = $this->menu('Perfeito. Qual serviço você deseja agendar?', $services);
                    }
                }
            } elseif ($stage === 'idle') {
                $services = $this->options($conversation, 'services');
                $conversation->requires_human = false;
                $conversation->bot_enabled = true;
                $state = ['stage' => 'service', 'services' => $services];
                $receivedAt = CarbonImmutable::parse($message->created_at)->setTimezone($conversation->organization->timezone ?: 'America/Sao_Paulo');
                $locallyResolvedDate = $this->interpreter->date($body, $receivedAt);
                if ($locallyResolvedDate) {
                    $state['requested_date'] = $locallyResolvedDate;
                }
                if ($period = $this->interpreter->period($body)) {
                    $state['requested_period'] = $period;
                }
                foreach (['date' => 'requested_date', 'period' => 'requested_period', 'time' => 'requested_time', 'time_relation' => 'requested_time_relation'] as $entity => $stateKey) {
                    if (filled($structuredEntities[$entity] ?? null)) {
                        // Relative dates and weekdays are deterministic in the tenant timezone.
                        // Do not let an external interpretation replace the date written by the customer.
                        if ($entity === 'date' && $locallyResolvedDate !== null) {
                            continue;
                        }
                        $state[$stateKey] = $structuredEntities[$entity];
                    }
                }
                $selected = $this->interpreter->service($body, $services);
                if ($selected) {
                    $professionals = $this->options($conversation, 'professionals', ['service_id' => $selected['id']]);
                    $state['stage'] = 'professional';
                    $state['service'] = $selected;
                    $state['professionals'] = $professionals;
                    unset($state['services']);
                    $reply = $this->menu('Entendi: '.$selected['name'].'. Com qual profissional?', $professionals);
                } else {
                    $reply = $this->catalogMenu($services, $catalogIds);
                }
            } elseif ($stage === 'service') {
                $selected = $this->choose($body, $state['services'] ?? [])
                    ?? $this->interpreter->service($body, $state['services'] ?? []);
                if (! $selected) {
                    $services = $state['services'] ?? [];
                    if ($catalogIds !== []) {
                        $services = $this->options($conversation, 'services');
                        $state['services'] = $services;
                    }
                    $reply = $this->catalogMenu($services, $catalogIds, 'Escolha o número de um serviço:');
                } else {
                    if (! empty($state['temporal_alternatives'])) {
                        $state['service'] = $selected;
                        unset($state['services']);
                        $reply = $this->offerAlternativeSlots($conversation, $state, 0);
                    } else {
                        $professionals = $this->options($conversation, 'professionals', ['service_id' => $selected['id']]);
                        $state = array_merge(array_intersect_key($state, array_flip(['requested_date', 'requested_period', 'requested_time', 'requested_time_relation'])),
                            ['stage' => 'professional', 'service' => $selected, 'professionals' => $professionals]);
                        $reply = $this->menu('Com qual profissional?', $professionals);
                    }
                }
            } elseif ($stage === 'professional') {
                $selected = $this->choose($body, $state['professionals'] ?? []);
                if (! $selected) {
                    $reply = $this->menu('Escolha o número de um profissional:', $state['professionals'] ?? []);
                } else {
                    $state = array_merge(array_intersect_key($state, array_flip(['requested_date', 'requested_period', 'requested_time', 'requested_time_relation'])),
                        ['stage' => 'date', 'service' => $state['service'], 'professional' => $selected]);
                    $reply = isset($state['requested_date'])
                        ? $this->offerSlots(
                            $conversation,
                            $state,
                            $state['requested_date'],
                            $state['requested_period'] ?? null,
                            $state['requested_time'] ?? null,
                            $state['requested_time_relation'] ?? null,
                        )
                        : "📅 *Qual data você prefere?*\n\nVocê pode responder: *hoje*, *amanhã*, *segunda*, *dia 20*, *20* ou *DD/MM/AAAA*.";
                }
            } elseif ($stage === 'date') {
                $receivedAt = CarbonImmutable::parse($message->created_at)->setTimezone($conversation->organization->timezone ?: 'America/Sao_Paulo');
                $date = $this->interpreter->dateAnswer($body, $receivedAt);
                if (! $date) {
                    $reply = "⚠️ *Não entendi a data*\n\nInforme uma data futura, como: *hoje*, *amanhã*, *segunda*, *dia 20*, *20* ou *DD/MM/AAAA*.";
                } else {
                    $period = $this->interpreter->period($body) ?? $state['requested_period'] ?? null;
                    $reply = $this->offerSlots(
                        $conversation,
                        $state,
                        $date,
                        $period,
                        $structuredEntities['time'] ?? $state['requested_time'] ?? null,
                        $structuredEntities['time_relation'] ?? $state['requested_time_relation'] ?? null,
                    );
                }
            } elseif ($stage === 'slot') {
                $navigation = Str::ascii($body);
                $requestedAnotherAlternative = in_array($body, ['outra opcao', 'outra opção', 'ver outra opcao', 'ver outra opção'], true)
                    && ! empty($state['temporal_alternatives']);
                if (in_array($navigation, ['mais horarios', 'proximos horarios', 'horarios anteriores', 'voltar horarios'], true)) {
                    $direction = in_array($navigation, ['mais horarios', 'proximos horarios'], true) ? 1 : -1;
                    $reply = $this->showSlotPage($state, (int) ($state['slot_page'] ?? 0) + $direction);
                } elseif ($requestedAnotherAlternative) {
                    $reply = $this->offerAlternativeSlots(
                        $conversation,
                        $state,
                        ((int) ($state['alternative_index'] ?? 0)) + 1,
                    );
                } else {
                    $selected = $this->choose($body, $state['slots'] ?? []);
                    if (! $selected) {
                        $reply = $this->showSlotPage($state, (int) ($state['slot_page'] ?? 0));
                    } else {
                        $state['stage'] = 'confirm';
                        $state['date'] = $selected['date'] ?? $state['date'] ?? null;
                        $state['professional'] = $selected['professional'] ?? $state['professional'] ?? null;
                        $state['slot'] = ['id' => $selected['id'], 'name' => $selected['time'] ?? $selected['name']];
                        $reply = sprintf("📋 *Confirme os dados do agendamento*\n\n• *Serviço:* %s\n• *Profissional:* %s\n• *Data:* %s\n• *Horário:* %s\n\nResponda *CONFIRMAR* para reservar ou *CANCELAR* para sair.",
                            $state['service']['name'], $state['professional']['name'],
                            Carbon::parse($state['date'])->format('d/m/Y'), $state['slot']['name']);
                    }
                }
            } elseif ($stage === 'confirm' && $body === 'confirmar') {
                $link = ExternalReference::query()->where([
                    'organization_id' => $conversation->organization_id,
                    'entity_type' => Contact::class, 'entity_id' => $conversation->contact_id,
                    'system' => 'erpro', 'resource_type' => 'customer',
                ])->first();
                $guest = null;
                $guestEnabled = data_get($conversation->organization->settings, 'services_automation.guest_booking_enabled') === true;
                if (! $link && $guestEnabled) {
                    $contact = Contact::query()->where('organization_id', $conversation->organization_id)
                        ->find($conversation->contact_id);
                    $rawPhone = trim((string) $contact?->phone);
                    $phone = preg_replace('/[^0-9]/', '', $rawPhone);
                    if ($contact && $message->sender_type === 'contact' && $message->status === 'received'
                        && preg_match('/^\+?[0-9().\s-]+$/D', $rawPhone)
                        && preg_match('/^[1-9][0-9]{7,14}$/D', $phone)) {
                        $guest = [
                            'client_name' => Str::limit(trim((string) $contact->name) ?: 'Cliente WhatsApp', 150, ''),
                            'client_phone' => $phone,
                        ];
                    }
                }
                if (! $link && $guest === null) {
                    $conversation->requires_human = true;
                    $conversation->bot_enabled = false;
                    if (! $guestEnabled) {
                        $state = ['stage' => 'idle'];
                    }
                    $reply = "👤 *Precisamos confirmar seu cadastro*\n\nPara concluir, um atendente precisa vincular seu cadastro à agenda. Seu atendimento já foi encaminhado.";
                } else {
                    try {
                        $booking = $this->erpro->postForAutomation($conversation->organization, 'appointments', [
                            ...($link ? ['customer_id' => (int) $link->external_id] : $guest),
                            'service_id' => (int) $state['service']['id'],
                            'professional_id' => (int) $state['professional']['id'],
                            'starts_at' => $state['slot']['id'],
                            'conversation_id' => (string) $conversation->id,
                            'contact_id' => (string) $conversation->contact_id,
                            'actor' => ['id' => 'n8n', 'name' => 'Atendimento guiado', 'role' => 'attendant'],
                        ], 'guided:'.$conversation->id.':'.$message->id);
                        $appointment = (array) $booking['data'];
                        // A stale ERPRO may accept the old contract while ignoring
                        // the guest phone. Never confirm an incompatible response.
                        if ($guest !== null) {
                            abort_unless(filled($appointment['id'] ?? null)
                                && ($appointment['customer_link_pending'] ?? false) === true
                                && ($appointment['status'] ?? null) === 'agendado', 502, 'guest_booking_requires_reconciliation');
                        }
                        $state = ['stage' => 'idle', 'appointment_id' => $appointment['id']];
                        $reply = sprintf("✅ *%s*\n\n• *Serviço:* %s\n• *Data:* %s às %s\n• *Profissional:* %s\n• *Valor:* R$ %s%s",
                            $guest !== null ? 'Horário reservado!' : 'Agendamento confirmado!',
                            $appointment['service']['name'], Carbon::parse($appointment['starts_at_local'])->format('d/m/Y'),
                            Carbon::parse($appointment['starts_at_local'])->format('H:i'), $appointment['professional']['name'],
                            number_format((float) $appointment['price'], 2, ',', '.'),
                            filled($appointment['establishment_address'] ?? null) ? "\n\n📍 *Endereço*\n".$appointment['establishment_address'] : '');
                        if ($guest !== null) {
                            $reply .= "\n\nSeu horário está reservado. A equipe poderá completar seu cadastro depois.";
                        }
                    } catch (SchedulingIntegrationException $exception) {
                        if ($exception->status !== 409) {
                            throw $exception;
                        }
                        $state['stage'] = 'date';
                        unset($state['slot'], $state['slots']);
                        $reply = "⚠️ *Horário indisponível*\n\nEsse horário acabou de ser ocupado. Envie outra data, como *amanhã* ou *dia 20*, para consultar novamente.";
                    }
                }
            } else {
                $reply = "📋 *Confirmação pendente*\n\nResponda *CONFIRMAR* para criar a reserva ou *CANCELAR* para sair.";
            }

            if ($handoffAfterReply && (isset($state['group']) || isset($state['group_review']))) {
                $state['handoff'] = true;
            }
            unset($state['handoff_notice']);
            $state['version'] = $contextVersion + 1;
            $state['last_message_id'] = $message->id;
            $state['updated_at'] = $message->created_at->toISOString();
            $metadata = $conversation->metadata ?? [];
            $metadata['guided_scheduling'] = $state;
            $conversation->metadata = $metadata;
            $conversation->save();
            $outboundPayload = ['source' => 'guided_scheduling', 'incoming_message_id' => $message->id];
            if ($quickReplies = $this->quickReplies($state, $reply)) {
                $outboundPayload['interactive'] = [
                    'type' => 'quick_reply',
                    'body' => $reply,
                    'options' => $quickReplies,
                ];
            }
            $outbound = $this->outbound->createSystemText($conversation, $reply,
                OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
                $outboundPayload,
                idempotencyKey: 'guided-scheduling:'.$conversation->id.':'.$message->id);
            if ($handoffAfterReply && (isset($state['group']) || isset($state['group_review']))) {
                // Authorize only the persisted terminal notice, never a caller-supplied payload flag.
                $state['handoff_notice'] = [
                    'message_id' => (int) $outbound->id,
                    'incoming_message_id' => (int) $message->id,
                    'context_version' => (int) $state['version'],
                    'body_hash' => hash('sha256', $reply),
                    'expires_at' => now()->addMinutes(5)->timestamp,
                ];
                $metadata['guided_scheduling'] = $state;
                $conversation->metadata = $metadata;
                $conversation->save();
            }
            if ($outbound->status === 'pending') {
                $this->outbound->request($outbound);
            }
            if ($handoffAfterReply) {
                $conversation->forceFill(['requires_human' => true, 'bot_enabled' => false])->save();
            }

            return ['status' => 'processed', 'processed' => true, 'stage' => $state['stage'],
                'reply_message_id' => $outbound->id, 'event_id' => $data['event_id'] ?? null];
        }, 3);

        return response()->json($result);
    }

    private function resumeAfterConsultation(array $state): string
    {
        return match ($state['stage'] ?? null) {
            GuidedGroupIntake::STAGE => app(GuidedGroupIntake::class)->prompt($state)['reply'],
            'service' => $this->menu('Qual serviço você deseja agendar?', (array) ($state['services'] ?? [])),
            'professional' => $this->menu('Com qual profissional?', (array) ($state['professionals'] ?? [])),
            'date' => 'Continuando: qual data você prefere?',
            'date_alternative' => $this->temporalAlternativesMenu((array) ($state['temporal_alternatives'] ?? []), $state['service_query'] ?? null),
            'slot' => $this->showSlotPage($state, (int) ($state['slot_page'] ?? 0)),
            'confirm' => 'Sua escolha permanece pendente. Responda CONFIRMAR para reservar o horário selecionado ou CANCELAR para sair.',
            'resume' => "Você tem um agendamento em andamento.\n1. Continuar\n2. Começar novamente\n3. Falar com a equipe",
            default => 'Vamos continuar seu agendamento.',
        };
    }

    private function reception(Conversation $conversation, bool $consult): string
    {
        $links = ExternalReference::query()->where([
            'organization_id' => $conversation->organization_id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
        ])->get();
        $reply = '👋 *Olá!* Como posso ajudar?';
        if ($links->count() !== 1) {
            return $consult
                ? "👤 *Validação necessária*\n\nA equipe precisa validar seu cadastro antes de consultar seus agendamentos."
                : $reply;
        }
        $link = $links->first();
        $phone = preg_replace('/\D+/', '', (string) $conversation->contact?->phone);
        $linkedPhone = preg_replace('/\D+/', '', (string) data_get($link->metadata, 'phone'));
        if (strlen($phone) < 10 || strlen($linkedPhone) < 10 || $phone !== $linkedPhone) {
            return $consult
                ? "👤 *Validação necessária*\n\nA equipe precisa validar o telefone do seu cadastro antes de consultar a agenda."
                : $reply;
        }
        try {
            $appointments = $this->options($conversation, 'customers/'.rawurlencode($link->external_id).'/appointments');
            $now = now($conversation->organization->timezone ?: 'America/Sao_Paulo');
            $appointments = array_values(array_filter($appointments, fn (array $appointment) => in_array($appointment['status'] ?? '', ['agendado', 'confirmado'], true)
                && filled($appointment['starts_at_local'] ?? null)
                && Carbon::parse($appointment['starts_at_local'], $now->timezone)->gte($now)));
            if ($appointments === []) {
                return $consult ? "📅 *Meus agendamentos*\n\nVocê não tem agendamentos futuros." : $reply;
            }
            $lines = array_map(fn (array $appointment) => sprintf("• *%s*\n  %s · %s\n  _%s_",
                data_get($appointment, 'service.name', 'Serviço'),
                Carbon::parse($appointment['starts_at_local'])->format('d/m/Y \à\s H:i'),
                data_get($appointment, 'professional.name', 'Profissional'),
                $appointment['status_label'] ?? $appointment['status']), array_slice($appointments, 0, $consult ? 10 : 1));

            return ($consult ? '📅 *Seus próximos agendamentos*' : '👋 *Olá!*\n\n📅 *Seu próximo agendamento*')
                ."\n\n".implode("\n\n", $lines);
        } catch (HttpException $exception) {
            return "⚠️ *Agenda temporariamente indisponível*\n\nNão consegui consultar seus agendamentos agora. Tente novamente ou fale com a equipe.";
        }
    }

    private function options(Conversation $conversation, string $path, array $query = []): array
    {
        try {
            return (array) ($this->erpro->getForAutomation($conversation->organization, $path, $query)['data'] ?? []);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage());
        }
    }

    private function choose(string $answer, array $options): ?array
    {
        $index = filter_var($answer, FILTER_VALIDATE_INT);
        if ($index === false && preg_match('/^(\d+)[\s.)-]/', $answer, $matches)) {
            $index = (int) $matches[1];
        }

        if ($index !== false && $index >= 1 && $index <= count($options)) {
            return $options[$index - 1];
        }

        foreach ($options as $option) {
            if (Str::lower((string) ($option['name'] ?? '')) === $answer) {
                return $option;
            }
        }

        return null;
    }

    private function catalogMenu(array $services, array $ids, string $fallback = 'Qual serviço você deseja agendar?'): string
    {
        $suggestions = GuidedCatalogSuggestions::resolve($services, $ids, 1);
        $title = $suggestions === []
            ? $fallback
            : 'Você quis dizer '.$suggestions[0]['name'].'? Confirme escolhendo a opção';

        return $this->menu($title, $services);
    }

    private function menu(string $title, array $options): string
    {
        if ($options === []) {
            return "⚠️ *Nenhuma opção disponível*\n\nDigite *ATENDENTE* para receber ajuda.";
        }
        $lines = array_map(fn (int $index, array $item) => '*'.($index + 1).'.* '.$item['name'], array_keys($options), $options);

        return '📋 *'.rtrim($title, ':?').'*'."\n\n".implode("\n", $lines)
            ."\n\nDigite o número da opção ou *ATENDENTE*.";
    }

    private function homeMenu(): string
    {
        return "\n\n*Escolha uma opção*\n\n"
            ."*1.* 📅 Agendar horário\n"
            ."*2.* 🗓️ Meus agendamentos\n"
            ."*3.* ✂️ Serviços e valores\n"
            .'*4.* 👤 Falar com a equipe';
    }

    private function offerSlots(
        Conversation $conversation,
        array &$state,
        string $date,
        ?string $period,
        ?string $time = null,
        ?string $timeRelation = null,
    ): string {
        $slots = $this->options($conversation, 'availability', [
            'service_id' => $state['service']['id'],
            'professional_id' => $state['professional']['id'], 'date' => $date,
        ]);
        $slots = $this->interpreter->slotsForPreference($slots, $period, $time, $timeRelation);
        if ($slots === []) {
            $state['stage'] = 'date';
            unset($state['requested_date'], $state['slots'], $state['slot_options'], $state['slot_page'], $state['slot_title']);
            $state['requested_period'] = $period;
            $state['requested_time'] = $time;
            $state['requested_time_relation'] = $timeRelation;

            return "🕐 *Nenhum horário disponível*\n\nNão há horários livres nessa data"
                .($period ? ' no período solicitado' : '').'. Informe outra data ou outro período.';
        }

        $state['stage'] = 'slot';
        $state['date'] = $date;
        $state['requested_period'] = $period;
        $state['requested_time'] = $time;
        $state['requested_time_relation'] = $timeRelation;
        $state['slot_options'] = array_map(fn (array $slot) => [
            'id' => (string) $slot['starts_at'], 'name' => (string) $slot['time'],
        ], array_values($slots));
        $state['slot_title'] = 'Horários disponíveis em '.Carbon::parse($date)->format('d/m/Y');

        return $this->showSlotPage($state, 0);
    }

    private function showSlotPage(array &$state, int $page): string
    {
        // A numbered choice only addresses the visible page.
        $options = array_values((array) ($state['slot_options'] ?? $state['slots'] ?? []));
        if ($options === []) {
            return $this->menu('Escolha o número de um horário', []);
        }

        $pageSize = 10;
        $lastPage = (int) floor((count($options) - 1) / $pageSize);
        $page = max(0, min($page, $lastPage));
        $state['slot_page'] = $page;
        $state['slots'] = array_slice($options, $page * $pageSize, $pageSize);
        $title = $state['slot_title'] ?? 'Escolha o número de um horário';
        if ($lastPage > 0) {
            $title .= ' ('.($page + 1).'/'.($lastPage + 1).')';
        }

        $reply = $this->menu($title, $state['slots']);
        if ($page < $lastPage) {
            $reply .= "\n\nDigite *MAIS HORÁRIOS* para ver os próximos horários.";
        }
        if ($page > 0) {
            $reply .= "\nDigite *HORÁRIOS ANTERIORES* para voltar.";
        }
        if ($this->hasAnotherSlotAlternative($state)) {
            $reply .= "\n\nSe nenhum servir, responda *OUTRA OPÇÃO* para consultar a próxima preferência.";
        }

        return $reply;
    }

    private function hasAnotherSlotAlternative(array $state): bool
    {
        return ! empty($state['temporal_alternatives'])
            && ((int) ($state['alternative_index'] ?? 0)) + 1 < count((array) $state['temporal_alternatives']);
    }

    private function temporalAlternativesMenu(array $alternatives, ?string $serviceQuery): string
    {
        $prefix = filled($serviceQuery) ? 'Entendi que você quer '.$serviceQuery.'. ' : '';
        $labels = array_map(function (array $alternative, int $index): string {
            $period = match ($alternative['period'] ?? null) {
                'morning' => 'de manhã',
                'afternoon' => 'à tarde',
                'evening' => 'à noite',
                default => null,
            };
            $time = match ($alternative['time_relation'] ?? null) {
                'after' => 'após '.($alternative['time'] ?? ''),
                'before' => 'até '.($alternative['time'] ?? ''),
                'exact' => 'às '.($alternative['time'] ?? ''),
                default => null,
            };
            $details = implode(', ', array_values(array_filter([$period, $time])));

            return ($index + 1).'. '.ucfirst((string) $alternative['date_expression'])
                .' ('.Carbon::parse($alternative['date'])->format('d/m').')'
                .($details !== '' ? ', '.$details : '');
        }, $alternatives, array_keys($alternatives));

        return ($prefix !== '' ? '💬 '.$prefix."\n\n" : '')
            ."📅 *Encontrei mais de uma opção*\n\nQual você prefere?\n\n"
            .implode("\n", $labels)."\n\nResponda com o número da opção ou *ATENDENTE*.";
    }

    private function offerAlternativeSlots(Conversation $conversation, array &$state, int $startIndex): string
    {
        $alternatives = array_values((array) ($state['temporal_alternatives'] ?? []));
        $professionals = array_slice($this->options($conversation, 'professionals', [
            'service_id' => $state['service']['id'],
        ]), 0, 10);
        $professionalQuery = Str::ascii(Str::lower(trim((string) ($state['professional_query'] ?? ''))));
        if ($professionalQuery !== '') {
            $matching = array_values(array_filter($professionals, function (array $professional) use ($professionalQuery): bool {
                $name = Str::ascii(Str::lower((string) ($professional['name'] ?? '')));

                return $name === $professionalQuery || str_contains($name, $professionalQuery);
            }));
            if ($matching !== []) {
                $professionals = $matching;
            } elseif (! in_array($state['professional_preference'] ?? null, ['flexible', 'any'], true)) {
                $state['stage'] = 'professional';
                $state['professionals'] = $professionals;

                return $this->menu('Não encontrei o profissional informado. Com quem você prefere?', $professionals);
            }
        }

        $unavailable = [];
        for ($index = max(0, $startIndex); $index < count($alternatives); $index++) {
            $alternative = $alternatives[$index];
            $available = [];
            foreach ($professionals as $professional) {
                $slots = $this->options($conversation, 'availability', [
                    'service_id' => $state['service']['id'],
                    'professional_id' => $professional['id'],
                    'date' => $alternative['date'],
                ]);
                foreach ($this->interpreter->slotsForPreference(
                    $slots,
                    $alternative['period'] ?? null,
                    $alternative['time'] ?? null,
                    $alternative['time_relation'] ?? null,
                ) as $slot) {
                    $available[] = [
                        'id' => (string) $slot['starts_at'],
                        'name' => (string) $slot['time'].' com '.$professional['name'],
                        'time' => (string) $slot['time'],
                        'date' => (string) $alternative['date'],
                        'professional' => ['id' => $professional['id'], 'name' => $professional['name']],
                    ];
                }
            }
            usort($available, fn (array $left, array $right) => [$left['id'], $left['professional']['name'], $left['professional']['id']]
                <=> [$right['id'], $right['professional']['name'], $right['professional']['id']]);
            $distinct = [];
            foreach ($available as $slot) {
                $distinct[$slot['id']] ??= $slot;
            }
            $available = array_values($distinct);
            if ($available === []) {
                $unavailable[] = $this->temporalAlternativeLabel($alternative);

                continue;
            }

            $state['stage'] = 'slot';
            $state['alternative_index'] = $index;
            $state['slot_options'] = $available;
            $state['slot_title'] = 'Tenho estes horários para '.$this->temporalAlternativeLabel($alternative);
            $prefix = $unavailable === [] ? '' : '⚠️ Não encontrei horários para '.implode(' nem ', $unavailable).".\n\n";

            return $prefix.$this->showSlotPage($state, 0);
        }

        $state['stage'] = 'date';
        unset($state['slots'], $state['slot_options'], $state['slot_page'], $state['slot_title']);

        return "🕐 *Nenhum horário disponível*\n\nNão encontrei horários nas opções informadas. Você prefere outra data ou quer falar com a equipe?";
    }

    private function temporalAlternativeLabel(array $alternative): string
    {
        $period = match ($alternative['period'] ?? null) {
            'morning' => 'de manhã',
            'afternoon' => 'à tarde',
            'evening' => 'à noite',
            default => null,
        };
        $time = match ($alternative['time_relation'] ?? null) {
            'after' => 'após '.($alternative['time'] ?? ''),
            'before' => 'até '.($alternative['time'] ?? ''),
            'exact' => 'às '.($alternative['time'] ?? ''),
            default => null,
        };

        return ucfirst((string) $alternative['date_expression'])
            .' ('.Carbon::parse($alternative['date'])->format('d/m').')'
            .(($details = implode(', ', array_values(array_filter([$period, $time])))) !== '' ? ', '.$details : '');
    }

    private function guidedButtonAction(mixed $replyId, string $stage, int $version): ?string
    {
        if (! is_string($replyId) || ! preg_match('/^guided:([a-z_]+):(\d+):([a-z0-9_-]+)$/', $replyId, $matches)) {
            return null;
        }
        if ($matches[1] !== $stage || (int) $matches[2] !== $version) {
            return '__expired_button__';
        }

        return match ($matches[3]) {
            'other' => 'outra opção',
            'next-slots' => 'mais horários',
            'previous-slots' => 'horários anteriores',
            'confirm' => 'confirmar',
            'cancel' => 'cancelar',
            'today' => 'hoje',
            'tomorrow' => 'amanhã',
            'day-after-tomorrow' => 'depois de amanhã',
            'human' => 'atendente',
            default => preg_match('/^choice-(\d+)$/', $matches[3], $choice) ? $choice[1] : null,
        };
    }

    /** @return array<int, array{id:string,title:string}> */
    private function quickReplies(array $state, string $reply): array
    {
        $stage = (string) ($state['stage'] ?? 'idle');
        $version = max(0, (int) ($state['version'] ?? 0));
        $choice = fn (string $action, string $title): array => [
            'id' => 'guided:'.$stage.':'.$version.':'.$action,
            'title' => mb_substr($title, 0, 20),
        ];

        return match ($stage) {
            'home' => [
                $choice('choice-1', 'Agendar horário'),
                $choice('choice-2', 'Meus agendamentos'),
                $choice('human', 'Falar com equipe'),
            ],
            'resume' => [
                $choice('choice-1', 'Continuar'),
                $choice('choice-2', 'Começar novamente'),
                $choice('choice-3', 'Falar com equipe'),
            ],
            'service' => $this->optionQuickReplies($choice, (array) ($state['services'] ?? [])),
            'professional' => $this->optionQuickReplies($choice, (array) ($state['professionals'] ?? [])),
            'date' => [
                $choice('today', 'Hoje'),
                $choice('tomorrow', 'Amanhã'),
                $choice('day-after-tomorrow', 'Depois de amanhã'),
            ],
            'slot' => $this->slotQuickReplies($choice, $state),
            'confirm' => [
                $choice('confirm', 'Confirmar'),
                $choice('cancel', 'Cancelar'),
            ],
            default => [],
        };
    }

    /** @param callable(string,string):array $choice */
    private function optionQuickReplies(callable $choice, array $options): array
    {
        if ($options === [] || count($options) > 3) {
            return [];
        }

        return array_map(
            fn (array $option, int $index): array => $choice('choice-'.($index + 1), (string) ($option['name'] ?? 'Opção '.($index + 1))),
            $options,
            array_keys($options),
        );
    }

    /** @param callable(string,string):array $choice */
    private function slotQuickReplies(callable $choice, array $state): array
    {
        $visible = array_values((array) ($state['slots'] ?? []));
        $all = (array) ($state['slot_options'] ?? $visible);
        $page = (int) ($state['slot_page'] ?? 0);
        $navigation = [];
        if (($page + 1) * 10 < count($all)) {
            $navigation[] = $choice('next-slots', 'Mais horários');
        }
        if ($page > 0) {
            $navigation[] = $choice('previous-slots', 'Horários anteriores');
        }
        if ($this->hasAnotherSlotAlternative($state)) {
            $navigation[] = $choice('other', 'Outra opção');
        }
        // Use text for the full numbered list instead of silently hiding options.
        if (count($visible) + count($navigation) > 3) {
            return $navigation;
        }

        return [
            ...$this->optionQuickReplies($choice, $visible),
            ...$navigation,
        ];
    }
}
