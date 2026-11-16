<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileConversationController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissions,
        private readonly DepartmentHierarchyService $hierarchy,
        private readonly ConversationAttachmentService $attachments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', 'in:open,closed,all'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = $this->permissions->applyVisibility(
            Conversation::query()->with(['contact:id,name,phone', 'currentDepartment:id,name']),
            $request->user(),
        );
        if (($input['status'] ?? 'open') === 'open') {
            $query->where('status', '!=', 'closed');
        } elseif ($input['status'] === 'closed') {
            $query->where('status', 'closed');
        }

        $page = $query->orderByDesc('last_message_at')->orderByDesc('id')->paginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Conversation $conversation) => [
                'id' => $conversation->id,
                'name' => $conversation->contact?->name ?: $conversation->contact?->phone ?: 'Contato',
                'preview' => $conversation->last_message,
                'last_message_at' => $conversation->last_message_at?->toISOString(),
                'unread_count' => $conversation->unread_count,
                'status' => $conversation->status,
                'department' => $conversation->currentDepartment?->name,
                'can_reply' => $this->permissions->canReply($request->user(), $conversation),
            ])->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($this->permissions->canView($request->user(), $conversation), 403);
        $input = $request->validate(['before_id' => ['nullable', 'integer', 'min:1']]);
        $messages = isset($input['before_id'])
            ? $this->hierarchy->visibleMessagesBeforeId($conversation, $request->user(), (int) $input['before_id'], 50)
            : $this->hierarchy->visibleMessagesForConversation($conversation, $request->user(), 50);
        $messages->loadMissing('attachments.transcription');
        $user = $request->user();

        return response()->json([
            'conversation' => ['id' => $conversation->id, 'can_reply' => $this->permissions->canReply($request->user(), $conversation)],
            'data' => $messages->map(fn (ConversationMessage $message) => [
                'id' => $message->id,
                'body' => $message->body,
                'direction' => $message->direction,
                'status' => $message->status,
                'created_at' => $message->created_at?->toISOString(),
                'attachments' => $user->hasFeature('attachments')
                    ? $message->attachments
                        ->filter(fn (ConversationAttachment $attachment) => $attachment->conversation_id === $message->conversation_id
                            && $attachment->organization_id === $user->organization_id
                            && $this->attachments->canUserViewAttachment($user, $attachment, $this->hierarchy))
                        ->map(fn (ConversationAttachment $attachment) => [
                            'id' => $attachment->id,
                            'name' => $attachment->display_name,
                            'media_type' => $attachment->media_type,
                            'mime_type' => $attachment->mime_type,
                            'file_size' => $attachment->file_size,
                            'url' => url("/api/v1/mobile/conversations/{$attachment->conversation_id}/attachments/{$attachment->id}"),
                            'transcript' => $user->hasFeature('audio_transcription')
                                && $attachment->transcription?->status === 'completed'
                                ? $attachment->transcription->transcript : null,
                        ])->values()
                    : [],
            ])->values(),
            'next_before_id' => $messages->first()?->id,
        ]);
    }
}
