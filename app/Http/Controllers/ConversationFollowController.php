<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationFollow;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ConversationFollowController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly DepartmentHierarchyService $departmentHierarchyService,
    ) {}

    public function store(Request $request, Conversation $conversation): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canView($request->user(), $conversation), 403);
        abort_unless((int) $request->user()->organization_id === (int) $conversation->organization_id, 403);

        $validated = $request->validate([
            'message_id' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
            'remind_at' => ['nullable', 'date', 'after:now'],
        ]);
        $messageId = isset($validated['message_id']) ? (int) $validated['message_id'] : null;
        if ($messageId && $this->departmentHierarchyService
            ->visibleMessagesByIds($conversation, $request->user(), [$messageId])
            ->isEmpty()) {
            throw ValidationException::withMessages([
                'message_id' => ['A mensagem escolhida não pertence a este atendimento ou não está visível para você.'],
            ]);
        }

        ConversationFollow::query()->upsert([[
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'user_id' => $request->user()->id,
            'conversation_message_id' => $messageId,
            'note' => $validated['note'] ?? null,
            'remind_at' => $validated['remind_at'] ?? null,
        ]], ['conversation_id', 'user_id'], ['conversation_message_id', 'note', 'remind_at', 'updated_at']);
        $follow = ConversationFollow::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        $conversation->touch();

        if ($request->expectsJson()) {
            return response()->json([
                'followed' => true,
                'message_id' => $follow->conversation_message_id,
                'feedback' => $messageId
                    ? 'Mensagem adicionada aos seus acompanhamentos.'
                    : 'Conversa adicionada aos seus acompanhamentos.',
            ]);
        }

        return back()->with('success', 'Conversa adicionada aos seus acompanhamentos.');
    }

    public function destroy(Request $request, Conversation $conversation): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canView($request->user(), $conversation), 403);
        abort_unless((int) $request->user()->organization_id === (int) $conversation->organization_id, 403);

        ConversationFollow::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $request->user()->id)
            ->delete();
        $conversation->touch();

        if ($request->expectsJson()) {
            return response()->json([
                'followed' => false,
                'message_id' => null,
                'feedback' => 'Conversa removida dos seus acompanhamentos.',
            ]);
        }

        return back()->with('success', 'Conversa removida dos seus acompanhamentos.');
    }
}
