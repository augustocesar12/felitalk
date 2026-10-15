<?php

namespace App\Services\Automation;

use App\Domain\Conversations\ConversationStatus;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Models\User;
use App\Services\Assignments\AssignmentService;
use App\Services\Conversations\ConversationLifecycleService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Tenancy\TenantContext;
use InvalidArgumentException;

final readonly class ActionRegistry
{
    public const ACTIONS = [
        'assign_department', 'assign_agent', 'set_priority', 'add_tag', 'change_status',
        'send_message', 'create_opportunity', 'trigger_webhook',
    ];

    public function __construct(
        private TenantContext $tenantContext,
        private AssignmentService $assignments,
        private ConversationLifecycleService $lifecycle,
        private OutboundIntentService $outboundIntents,
    ) {}

    public function execute(string $name, array $parameters, Conversation $conversation): array
    {
        if (! in_array($name, self::ACTIONS, true)) {
            throw new InvalidArgumentException("Rule action [{$name}] is not registered.");
        }

        $this->tenantContext->assertOrganization((int) $conversation->organization_id);

        return match ($name) {
            'assign_department' => $this->assignDepartment($conversation, $parameters),
            'assign_agent' => $this->assignAgent($conversation, $parameters),
            'set_priority' => $this->setPriority($conversation, $parameters),
            'add_tag' => $this->addTag($conversation, $parameters),
            'change_status' => $this->changeStatus($conversation, $parameters),
            'send_message' => $this->sendMessage($conversation, $parameters),
            'create_opportunity' => $this->createOpportunity($conversation, $parameters),
            'trigger_webhook' => $this->triggerWebhook($conversation, $parameters),
        };
    }

    private function assignDepartment(Conversation $conversation, array $parameters): array
    {
        $department = Department::query()->where('organization_id', $this->tenantContext->id())
            ->findOrFail($parameters['department_id'] ?? 0);
        $this->assignments->transferDepartment($conversation, $department, reason: $parameters['reason'] ?? 'automation');

        return ['department_id' => $department->id];
    }

    private function assignAgent(Conversation $conversation, array $parameters): array
    {
        $agent = User::query()->where('organization_id', $this->tenantContext->id())
            ->findOrFail($parameters['agent_id'] ?? 0);
        $this->assignments->assign($conversation, $agent, strategy: 'fixed_agent', reason: 'automation');

        return ['agent_id' => $agent->id];
    }

    private function setPriority(Conversation $conversation, array $parameters): array
    {
        $priority = (string) ($parameters['priority'] ?? '');
        if (! array_key_exists($priority, Conversation::priorityOptions())) {
            throw new InvalidArgumentException('Invalid priority action value.');
        }
        $conversation->forceFill(['priority' => $priority])->save();

        return ['priority' => $priority];
    }

    private function addTag(Conversation $conversation, array $parameters): array
    {
        $tag = Tag::query()->where('organization_id', $this->tenantContext->id())->findOrFail($parameters['tag_id'] ?? 0);
        $contact = $conversation->contact()->where('organization_id', $this->tenantContext->id())->firstOrFail();
        $contact->tags()->syncWithoutDetaching([$tag->id => ['organization_id' => $this->tenantContext->id()]]);

        return ['tag_id' => $tag->id];
    }

    private function changeStatus(Conversation $conversation, array $parameters): array
    {
        $status = ConversationStatus::tryFrom((string) ($parameters['status'] ?? ''))
            ?? throw new InvalidArgumentException('Invalid canonical conversation status.');
        $this->lifecycle->transition($conversation, $status);

        return ['status' => $status->value];
    }

    private function sendMessage(Conversation $conversation, array $parameters): array
    {
        $body = trim((string) ($parameters['body'] ?? ''));
        if ($body === '') {
            throw new InvalidArgumentException('A message body is required.');
        }
        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
            ['source' => 'automation_rule'],
        );
        $this->outboundIntents->request($message);

        return ['message_id' => $message->id];
    }

    private function createOpportunity(Conversation $conversation, array $parameters): array
    {
        $stage = PipelineStage::query()->where('organization_id', $this->tenantContext->id())
            ->where('pipeline_id', $parameters['pipeline_id'] ?? 0)->findOrFail($parameters['stage_id'] ?? 0);
        $opportunity = Opportunity::query()->create([
            'organization_id' => $this->tenantContext->id(),
            'pipeline_id' => $stage->pipeline_id,
            'pipeline_stage_id' => $stage->id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'owner_id' => $conversation->assigned_user_id,
            'department_id' => $conversation->current_department_id,
            'title' => trim((string) ($parameters['title'] ?? 'Nova oportunidade')),
            'source' => 'automation',
            'channel' => $conversation->origin,
            'probability' => $stage->default_probability,
            'status' => 'open',
        ]);

        return ['opportunity_id' => $opportunity->id];
    }

    private function triggerWebhook(Conversation $conversation, array $parameters): array
    {
        $event = trim((string) ($parameters['event'] ?? 'automation.triggered'));
        if (! preg_match('/\A[a-z][a-z0-9_.-]{2,99}\z/', $event)) {
            throw new InvalidArgumentException('Invalid webhook event name.');
        }
        $domainEvent = $this->events->record($conversation->organization_id, $conversation->id, $event,
            ['conversation_id' => $conversation->id, 'data' => $parameters['data'] ?? []],
            'rule-webhook:'.$conversation->id.':'.hash('sha256', json_encode($parameters)));

        return ['event_id' => $domainEvent->event_id];
    }
}
