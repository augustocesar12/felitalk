<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class LegacyConversationCleanup
{
    public const BATCH_SIZE = 200;

    public function cutoff(Organization $organization, string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, $organization->timezone ?: config('app.timezone'))
            ->addDay()->utc();
    }

    public function candidates(Organization $organization, CarbonImmutable $cutoff): Builder
    {
        return Conversation::query()
            ->where('organization_id', $organization->id)
            ->where('created_at', '<', $cutoff)
            ->where(fn (Builder $query) => $query->whereNull('last_message_at')->orWhere('last_message_at', '<', $cutoff))
            ->whereDoesntHave('messages', fn (Builder $query) => $query->where('created_at', '>=', $cutoff))
            ->whereDoesntHave('messages', fn (Builder $query) => $query
                ->where('direction', 'outbound')->whereIn('status', ['pending', 'sending', 'failed']));
    }

    public function execute(Organization $organization, CarbonImmutable $cutoff, User $actor): int
    {
        $ids = $this->candidates($organization, $cutoff)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id');
        $processed = 0;

        foreach ($ids as $id) {
            DB::transaction(function () use ($organization, $cutoff, $actor, $id, &$processed): void {
                $conversation = Conversation::query()
                    ->where('organization_id', $organization->id)->whereKey($id)->lockForUpdate()->first();

                if (! $conversation || ! $this->candidates($organization, $cutoff)->whereKey($id)->exists()) {
                    return;
                }

                if ($conversation->status !== 'closed') {
                    $conversation->forceFill([
                        'status' => 'closed',
                        'closed_by' => $actor->id,
                        'closed_at' => now(),
                    ])->save();
                    $conversation->events()->create([
                        'organization_id' => $organization->id,
                        'department_id' => $conversation->current_department_id,
                        'user_id' => $actor->id,
                        'event_type' => 'conversation.closed',
                        'description' => 'Atendimento antigo encerrado na limpeza administrativa, sem mensagem ao contato.',
                    ]);
                }

                $conversation->events()->create([
                    'organization_id' => $organization->id,
                    'department_id' => $conversation->current_department_id,
                    'user_id' => $actor->id,
                    'event_type' => 'conversation.deleted',
                    'description' => 'Atendimento antigo ocultado na limpeza administrativa; historico preservado.',
                ]);
                $conversation->forceFill(['deleted_by' => $actor->id])->save();
                $conversation->delete();
                $processed++;
            });
        }

        return $processed;
    }
}
