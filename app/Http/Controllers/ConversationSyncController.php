<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Services\WhatsApp\BusinessHoursService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
            'full_sync' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'before_at' => ['nullable', 'date'],
            'filter' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:120'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'active_conversation_id' => ['nullable', 'integer', 'min:1'],
            'known_ids' => ['nullable', 'string', 'max:1000'],
        ]);
        $organizationId = (int) $request->user()->organization_id;
        $cursor = (int) ($validated['cursor'] ?? 0);

        // Watermarks survive even when the entire retained feed has been purged.
        $floor = (int) DB::table('conversation_change_watermarks')
            ->where('organization_id', $organizationId)->value('purged_through');
        $oldest = (int) ConversationChange::query()->where('organization_id', $organizationId)->min('id');
        if ($request->boolean('full_sync')) {
            return $this->snapshot($request, $validated, max($floor, $oldest));
        }
        if ($cursor < $floor || ($cursor > 0 && $oldest > 0 && $cursor < $oldest)) {
            return response()->json([
                'requires_full_sync' => true,
                'cursor' => max($floor, (int) ConversationChange::query()->where('organization_id', $organizationId)->max('id')),
            ]);
        }

        $changes = ConversationChange::query()
            ->where('organization_id', $organizationId)
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit(101)
            ->get();
        if ($changes->isEmpty()) {
            return response()->json(['cursor' => $cursor, 'changes' => []]);
        }
        $hasMore = $changes->count() > 100;
        $changes = $changes->take(100);
        $nextCursor = (int) ($changes->last()?->id ?? $cursor);
        $conversationIds = $changes->pluck('conversation_id')->filter()->unique()->values();
        $conversations = Conversation::query()
            ->with(['contact', 'currentDepartment.businessHours', 'assignedUser'])
            ->withExists(['follows as is_followed' => fn ($query) => $query->where('user_id', $request->user()->id)])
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
                if (in_array((int) $conversationId, $knownIds, true)) {
                    $removed[] = (int) $conversationId;
                }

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

    private function snapshot(Request $request, array $filters, int $floor): JsonResponse
    {
        $organizationId = (int) $request->user()->organization_id;
        // Capture BEFORE reading cards: concurrent changes will be reconciled next.
        $cursor = max($floor, (int) ConversationChange::query()->where('organization_id', $organizationId)->max('id'));
        $base = $this->permissionService->applyVisibility(
            Conversation::query()->where('organization_id', $organizationId), $request->user());
        $page = (int) ($filters['page'] ?? 1);
        $query = (clone $base)->with(['contact', 'currentDepartment.businessHours', 'assignedUser'])
            ->withExists(['follows as is_followed' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->orderByDesc('last_message_at')->orderByDesc('id');
        if (isset($filters['before_id'])) {
            $beforeId = (int) $filters['before_id'];
            $beforeAt = $filters['before_at'] ?? null;
            $query->where(function ($query) use ($beforeId, $beforeAt) {
                if ($beforeAt) {
                    $query->where('last_message_at', '<', $beforeAt)
                        ->orWhere(function ($query) use ($beforeId, $beforeAt) {
                            $query->where('last_message_at', $beforeAt)->where('id', '<', $beforeId);
                        })->orWhereNull('last_message_at');
                } else {
                    $query->whereNull('last_message_at')->where('id', '<', $beforeId);
                }
            });
        }
        $pageItems = $query->lazy(100)
            ->filter(fn ($conversation) => $this->matches($conversation, $filters, $request))
            ->skip(isset($filters['before_id']) ? 0 : ($page - 1) * 20)->take(21)->values();
        $hasMore = $pageItems->count() > 20;
        $visiblePage = $pageItems->take(20);
        $last = $visiblePage->last();
        $items = $visiblePage->map(fn ($conversation) => [
            'id' => (int) $conversation->id,
            'unread_count' => (int) $conversation->unread_count,
            'html' => view('conversations.partials.conversation-item', [
                'item' => $conversation,
                'activeConversationId' => (int) ($filters['active_conversation_id'] ?? 0),
                'toneIndex' => (($conversation->id - 1) % 5) + 1,
            ])->render(),
        ])->values()->all();

        return response()->json([
            'full_sync' => true, 'cursor' => $cursor, 'changes' => [],
            'conversations' => $items, 'unread_total' => (int) (clone $base)->sum('unread_count'),
            'has_more' => $hasMore, 'page' => $page,
            'next_before_id' => $hasMore ? $last?->id : null,
            'next_before_at' => $hasMore ? $last?->last_message_at?->format('Y-m-d H:i:s') : null,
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
            'followed' => (bool) ($conversation->is_followed ?? false),
            'outside_hours' => $conversation->currentDepartment
                && ! $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment),
            default => true,
        };
    }
}
