<?php

namespace App\Services\Automation;

use App\Models\AutomationRule;
use App\Models\Conversation;
use App\Models\DomainEvent;
use App\Models\RuleExecution;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class RuleExecutor
{
    public function __construct(
        private TenantContext $tenantContext,
        private ConditionEvaluator $conditions,
        private ActionRegistry $actions,
    ) {}

    public function execute(
        AutomationRule $rule,
        Conversation $conversation,
        array $facts,
        ?DomainEvent $event = null,
        bool $dryRun = false,
        int $executionDepth = 0,
        ?string $correlationId = null,
    ): array {
        $this->tenantContext->assertOrganization((int) $rule->organization_id);
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $maximum = (int) config('operations.automation.max_chained_actions', 10);

        if ($executionDepth >= $maximum || count($rule->actions ?? []) + $executionDepth > $maximum) {
            throw new RuntimeException('Rule execution exceeded the maximum chained action depth.');
        }

        $matched = $this->conditions->evaluate($rule->conditions ?? [], $facts);
        $plan = collect($rule->actions ?? [])->map(fn (array $action): array => [
            'action' => $action['action'] ?? null,
            'parameters' => $action['parameters'] ?? [],
        ])->all();

        if ($dryRun || ! $matched) {
            return ['matched' => $matched, 'dry_run' => $dryRun, 'conditions' => $rule->conditions, 'actions' => $plan];
        }

        $deduplicationKey = implode(':', [
            $rule->id, $event?->id ?? 'manual', $conversation->id, $correlationId ?? 'none',
        ]);
        $existing = RuleExecution::query()->where('organization_id', $this->tenantContext->id())
            ->where('automation_rule_id', $rule->id)
            ->where('conversation_id', $conversation->id)
            ->where('matched_conditions->deduplication_key', $deduplicationKey)
            ->first();

        if ($existing) {
            return ['matched' => true, 'duplicate' => true, 'execution_id' => $existing->execution_id];
        }

        return DB::transaction(function () use ($rule, $conversation, $event, $correlationId, $deduplicationKey, $plan): array {
            $execution = RuleExecution::query()->create([
                'execution_id' => (string) Str::uuid(),
                'organization_id' => $this->tenantContext->id(),
                'automation_rule_id' => $rule->id,
                'domain_event_id' => $event?->id,
                'conversation_id' => $conversation->id,
                'status' => 'processing',
                'matched_conditions' => ['matched' => true, 'deduplication_key' => $deduplicationKey],
                'started_at' => now(),
            ]);
            $executed = [];

            try {
                foreach ($plan as $action) {
                    $executed[] = [
                        'action' => $action['action'],
                        'result' => $this->actions->execute((string) $action['action'], $action['parameters'], $conversation->fresh()),
                    ];
                }
                $execution->update(['status' => 'completed', 'executed_actions' => $executed, 'finished_at' => now()]);
            } catch (\Throwable $exception) {
                $execution->update(['status' => 'failed', 'executed_actions' => $executed,
                    'error' => $exception::class, 'finished_at' => now()]);
                throw $exception;
            }

            return ['matched' => true, 'dry_run' => false, 'execution_id' => $execution->execution_id,
                'correlation_id' => $correlationId, 'actions' => $executed];
        });
    }
}
