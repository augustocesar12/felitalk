<?php

namespace App\Services\Opportunities;

use App\Models\Conversation;
use App\Models\DomainEvent;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Messaging\DomainEventBus;
use App\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class OpportunityService
{
    public function __construct(
        private TenantContext $tenantContext,
        private AuditTrailService $audit,
        private DomainEventBus $events,
    ) {}

    public function createFromConversation(Conversation $conversation, PipelineStage $stage, array $attributes, User $actor): Opportunity
    {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $this->assertStage($stage);

        return DB::transaction(function () use ($conversation, $stage, $attributes, $actor): Opportunity {
            [$opportunity] = $this->create($conversation, $stage, $attributes, $actor);

            return $opportunity;
        });
    }

    /**
     * @return array{opportunity: Opportunity, event: DomainEvent}
     */
    public function createFromIntegration(
        Conversation $conversation,
        PipelineStage $stage,
        array $attributes,
        string $integrationName,
        int $integrationApplicationId,
    ): array {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $this->assertStage($stage);

        return DB::transaction(function () use ($conversation, $stage, $attributes, $integrationName, $integrationApplicationId): array {
            [$opportunity, $event] = $this->create($conversation, $stage, $attributes + [
                'source' => Str::limit($integrationName, 80, ''),
                'metadata' => ['integration_application_id' => $integrationApplicationId],
            ], null, 'integration');

            return ['opportunity' => $opportunity, 'event' => $event];
        });
    }

    /**
     * @return array{Opportunity, DomainEvent}
     */
    private function create(
        Conversation $conversation,
        PipelineStage $stage,
        array $attributes,
        ?User $actor,
        string $auditSource = 'application',
    ): array {
        $opportunity = Opportunity::query()->create([
            'organization_id' => $this->tenantContext->id(),
            'pipeline_id' => $stage->pipeline_id,
            'pipeline_stage_id' => $stage->id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'owner_id' => $attributes['owner_id'] ?? $conversation->assigned_user_id ?? $actor?->id,
            'department_id' => $conversation->current_department_id,
            'title' => $attributes['title'],
            'description' => $attributes['description'] ?? null,
            'source' => $attributes['source'] ?? 'conversation',
            'channel' => $conversation->origin,
            'estimated_value' => $attributes['estimated_value'] ?? 0,
            'probability' => $attributes['probability'] ?? $stage->default_probability,
            'expected_close_date' => $attributes['expected_close_date'] ?? null,
            'status' => 'open',
            'metadata' => $attributes['metadata'] ?? null,
        ]);

        $this->activity($opportunity, $actor, 'created', null, $opportunity->only([
            'pipeline_stage_id', 'owner_id', 'status', 'estimated_value',
        ]));
        $this->audit->record('opportunity.created', $opportunity, [], $opportunity->getAttributes(), $actor, $auditSource);
        $event = $this->events->record($opportunity->organization_id, $conversation->id, 'opportunity.created',
            ['opportunity_id' => $opportunity->id, 'opportunity_type' => 'opportunities'],
            'opportunity:created:'.$opportunity->id);

        return [$opportunity, $event];
    }

    public function moveToStage(Opportunity $opportunity, PipelineStage $stage, User $actor, ?int $expectedStageId = null): Opportunity
    {
        $this->tenantContext->assertOrganization((int) $opportunity->organization_id);
        $this->assertStage($stage);

        if ((int) $stage->pipeline_id !== (int) $opportunity->pipeline_id) {
            throw new DomainException('The stage does not belong to the opportunity pipeline.');
        }

        return DB::transaction(function () use ($opportunity, $stage, $actor, $expectedStageId): Opportunity {
            $locked = Opportunity::query()->where('organization_id', $this->tenantContext->id())
                ->lockForUpdate()->findOrFail($opportunity->id);
            abort_if($expectedStageId !== null && (int) $locked->pipeline_stage_id !== $expectedStageId,
                409, 'A oportunidade mudou em outra sessão. Atualize o quadro.');
            if ((int) $locked->pipeline_stage_id === (int) $stage->id) {
                return $locked;
            }
            $before = $locked->only(['pipeline_stage_id', 'probability', 'status', 'won_at', 'lost_at']);
            $status = in_array($stage->type, ['won', 'lost'], true) ? $stage->type : 'open';
            $locked->forceFill([
                'pipeline_stage_id' => $stage->id,
                'probability' => $stage->default_probability,
                'status' => $status,
                'won_at' => $status === 'won' ? now() : null,
                'lost_at' => $status === 'lost' ? now() : null,
            ])->save();
            $after = $locked->only(['pipeline_stage_id', 'probability', 'status', 'won_at', 'lost_at']);
            $this->activity($locked, $actor, 'stage_changed', $before, $after);
            $this->audit->record('opportunity.stage_changed', $locked, $before, $after, $actor);
            $this->events->record($locked->organization_id, $locked->conversation_id, 'opportunity.stage_changed',
                ['opportunity_id' => $locked->id, 'stage_id' => $stage->id],
                'opportunity:stage:'.$locked->id.':'.$stage->id.':'.$locked->updated_at->timestamp);

            return $locked;
        });
    }

    private function assertStage(PipelineStage $stage): void
    {
        $this->tenantContext->assertOrganization((int) $stage->organization_id);
    }

    private function activity(Opportunity $opportunity, ?User $actor, string $type, ?array $before, array $after): void
    {
        $opportunity->activities()->create([
            'organization_id' => $this->tenantContext->id(),
            'actor_id' => $actor?->id,
            'type' => $type,
            'before' => $before,
            'after' => $after,
            'occurred_at' => now(),
        ]);
    }
}
