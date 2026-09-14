<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Services\WhatsApp\BusinessHoursService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversationSyncController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly BusinessHoursService $businessHoursService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:0'],
            'filter' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:120'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'active_conversation_id' => ['nullable', 'integer', 'min:1'],
            'known_ids' => ['nullable', 'string', 'max:1000'],
        ]);
        $organizationId = (int) $request->user()->organization_id;
        $cursor = (int) ($validated['cursor'] ?? 0);

        $changes = ConversationChange::query()
            ->where('organization_id', $organizationId)
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit(101)
            ->get();
        $hasMore = $changes->count() > 100;
        $changes = $changes->take(100);
        $nextCursor = (int) ($changes->last()?->id ?? $cursor);
        $conversationIds = $changes->pluck('conversation_id')->filter()->unique()->values();
        $conversations = Conversation::query()
            ->with(['contact', 'currentDepartment.businessHours', 'assignedUser'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', $conversationIds)
            ->get()
            ->keyBy('id');
        $knownIds = collect(explode(',', (string) ($validated['known_ids'] ?? '')))
            ->map(fn (string $id) => (int) trim($id))
            ->filter()
            ->take(50)
            ->all();

        $visible = [];
        $removed = [];
        $authorizedConversationIds = [];
        foreach ($conversationIds as $conversationId) {
            $conversation = $conversations->get($conversationId);
            if (! $conversation) {
                if (in_array((int) $conversationId, $knownIds, true)) {
                    $removed[] = (int) $conversationId;
                    $authorizedConversationIds[] = (int) $conversationId;
                }

                continue;
            }
            if (! $this->permissionService->canView($request->user(), $conversation)) {
                continue;
            }
            $authorizedConversationIds[] = (int) $conversationId;

            if (! $this->matches($conversation, $validated, $request)) {
                $removed[] = (int) $conversationId;

                continue;
            }

            $visible[] = [
                'id' => (int) $conversation->id,
                'unread_count' => (int) $conversation->unread_count,
                'last_message_at' => $conversation->last_message_at?->toISOString(),
                'html' => view('conversations.partials.conversation-item', [
                    'item' => $conversation,
                    'activeConversationId' => (int) ($validated['active_conversation_id'] ?? 0),
                    'toneIndex' => (($conversation->id - 1) % 5) + 1,
                ])->render(),
            ];
        }

        return response()->json([
            'cursor' => $nextCursor,
            'has_more' => $hasMore,
            'changes' => $changes
                ->whereIn('conversation_id', $authorizedConversationIds)
                ->map(fn (ConversationChange $change) => [
                    'cursor' => (int) $change->id,
                    'conversation_id' => $change->conversation_id,
                    'message_id' => $change->message_id,
                    'change' => $change->change,
                    'correlation_id' => $change->correlation_id,
                    'occurred_at' => $change->created_at?->toISOString(),
                ])->values(),
            'conversations' => $visible,
            'removed' => array_values(array_unique($removed)),
            'unread_total' => (int) $this->permissionService
                ->applyVisibility(Conversation::query(), $request->user())
                ->sum('unread_count'),
            'server_time' => now()->toISOString(),
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function matches(Conversation $conversation, array $filters, Request $request): bool
    {
        $departmentId = (int) ($filters['department_id'] ?? 0);
        if ($departmentId > 0 && (int) $conversation->current_department_id !== $departmentId) {
            return false;
        }

        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '' && ! str_contains(mb_strtolower(implode(' ', [
            $conversation->last_message,
            $conversation->contact?->name,
            $conversation->contact?->phone,
        ])), $search)) {
            return false;
        }

        return match ((string) ($filters['filter'] ?? 'all')) {
            'mine' => (int) $conversation->assigned_user_id === (int) $request->user()->id,
            'unread' => $conversation->unread_count > 0,
            'waiting', 'open', 'closed' => $conversation->status === $filters['filter'],
            'internal' => $conversation->origin === 'internal_portal',
            'external' => $conversation->origin !== 'internal_portal',
            'tickets' => $conversation->isInternalPortal() && $conversation->internalRequestType() === 'ticket',
            'unassigned' => $conversation->status !== 'closed' && ! $conversation->assigned_user_id,
            'outside_hours' => $conversation->currentDepartment
                && ! $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment),
            default => true,
        };
    }
}
