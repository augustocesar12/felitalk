<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\Scheduling\ServicesAutomationPolicy;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileConversationController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissions,
        private readonly DepartmentHierarchyService $hierarchy,
        private readonly ConversationAttachmentService $attachments,
        private readonly ConversationAudioTranscriptionService $transcriptions,
        private readonly ServicesAutomationPolicy $automation,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', 'in:open,closed,all'],
            'page' => ['nullable', 'integer', 'min:1'],
            'phone' => ['nullable', 'string', 'max:30'],
            'q' => ['nullable', 'string', 'max:100'],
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
        if (filled($input['phone'] ?? null)) {
            $digits = preg_replace('/\D+/', '', $input['phone']);
            abort_unless(strlen($digits) >= 10, 422, 'Informe um telefone válido.');
            $suffix = substr($digits, -(strlen($digits) >= 11 ? 11 : 10));
            $query->whereHas('contact', fn ($contact) => $contact->whereRaw(
                "SUBSTR(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), '(', ''), ')', ''), '-', ''), ' ', ''), ?) = ?",
                [-strlen($suffix), $suffix],
            ));
        }
        if (filled($input['q'] ?? null)) {
            $term = trim($input['q']);
            $query->where(function ($search) use ($term): void {
                $search->whereHas('contact', fn ($contact) => $contact
                    ->where('name', 'like', '%'.$term.'%')
                    ->orWhere('phone', 'like', '%'.$term.'%'))
                    ->orWhere('last_message', 'like', '%'.$term.'%');
            });
        }

        $page = $query->orderByDesc('last_message_at')->orderByDesc('id')->paginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(
                fn (Conversation $conversation) => $this->conversationPayload($conversation, $request->user())
            )->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /** @return array<string, mixed> */
    private function conversationPayload(Conversation $conversation, User $user): array
    {
        $engine = $this->automation->engine($conversation);
        $contextKey = $engine === ServicesAutomationPolicy::ENGINE_V2 ? 'services_context' : 'guided_scheduling';
        $context = (array) data_get($conversation->metadata, $contextKey, []);
        $paused = (bool) $conversation->requires_human || $conversation->assigned_user_id !== null
            || $this->automation->hasActiveHumanHandoff($conversation);
        $automationAvailable = $this->automation->enabledForConversation($conversation);
        $canReply = $this->permissions->canReply($user, $conversation);
        $canReopen = $this->permissions->canReopen($user, $conversation);
        $canContinue = $automationAvailable && $context !== [] && ($context['stage'] ?? 'idle') !== 'idle'
            && ! ($context['handoff'] ?? false)
            && (! isset($context['expires_at']) || now()->lt(Carbon::parse($context['expires_at'])));

        return [
            'id' => $conversation->id,
            'name' => $conversation->contact?->name ?: $conversation->contact?->phone ?: 'Contato',
            'phone' => $conversation->contact?->phone,
            'preview' => $conversation->last_message,
            'last_message_at' => $conversation->last_message_at?->toISOString(),
            'unread_count' => $conversation->unread_count,
            'automation' => [
                'version' => (int) ($context['version'] ?? 0),
                'generation' => (int) ($context['generation'] ?? 0),
                'paused' => $paused,
                'enabled' => (bool) $conversation->bot_enabled && $automationAvailable,
                'engine' => $engine,
                'block_reason' => $this->automation->blockReason($conversation),
                'can_resume' => $conversation->status !== 'closed' && $paused && $canReply && $automationAvailable,
                'can_continue' => $canContinue,
                'can_restart' => $automationAvailable,
            ],
            'status' => $conversation->status,
            'department' => $conversation->currentDepartment?->name,
            'can_reply' => $canReply,
            'can_claim' => $this->permissions->canAssign($user, $conversation),
            'can_close' => $this->permissions->canClose($user, $conversation),
            'can_reopen' => $canReopen,
        ];
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($this->permissions->canView($request->user(), $conversation), 403);
        $input = $request->validate(['before_id' => ['nullable', 'integer', 'min:1']]);
        $messages = isset($input['before_id'])
            ? $this->hierarchy->visibleMessagesBeforeId($conversation, $request->user(), (int) $input['before_id'], 51)
            : $this->hierarchy->visibleMessagesForConversation($conversation, $request->user(), 51);
        $hasMore = $messages->count() > 50;
        if ($hasMore) {
            $messages = $messages->slice(1)->values();
        }
        $messages->loadMissing('attachments.transcription');
        $user = $request->user();

        return response()->json([
            'conversation' => $this->conversationPayload($conversation, $user),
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
                            'transcription_url' => url("/api/v1/mobile/conversations/{$attachment->conversation_id}/attachments/{$attachment->id}/transcription"),
                            'transcript' => $user->hasFeature('audio_transcription')
                                && $attachment->transcription?->status === 'completed'
                                ? $attachment->transcription->transcript : null,
                            'transcription_status' => $user->hasFeature('audio_transcription')
                                ? $attachment->transcription?->status : 'unlicensed',
                            'can_transcribe' => $attachment->direction === 'inbound'
                                && ! $user->isViewer()
                                && $user->hasFeature('audio_transcription')
                                && $this->transcriptions->isConfigured()
                                && $this->transcriptions->isEligible($attachment),
                        ])->values()
                    : [],
            ])->values(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? $messages->first()?->id : null,
        ]);
    }

    public function transcribe(Request $request, Conversation $conversation, ConversationAttachment $attachment): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->permissions->canView($user, $conversation), 403);
        abort_unless($attachment->conversation_id === $conversation->id, 404);
        abort_unless($attachment->organization_id === $user->organization_id, 403);
        abort_unless($this->attachments->canUserViewAttachment($user, $attachment, $this->hierarchy), 403);
        abort_unless(! $user->isViewer() && $user->hasFeature('audio_transcription'), 403);
        abort_unless($this->transcriptions->isConfigured() && $this->transcriptions->isEligible($attachment)
            && $attachment->direction === 'inbound', 422);

        $retry = $request->boolean('retry');
        $transcription = ConversationAttachmentTranscription::query()->firstOrCreate(
            ['conversation_attachment_id' => $attachment->id],
            [
                'organization_id' => $attachment->organization_id,
                'conversation_id' => $attachment->conversation_id,
                'conversation_message_id' => $attachment->conversation_message_id,
                'provider' => 'openai',
                'status' => ConversationAttachmentTranscription::STATUS_PENDING,
            ],
        );
        if ($transcription->wasRecentlyCreated || ($retry && in_array($transcription->status, [
            ConversationAttachmentTranscription::STATUS_FAILED,
            ConversationAttachmentTranscription::STATUS_SKIPPED,
        ], true))) {
            $force = ! $transcription->wasRecentlyCreated;
            if ($force) {
                $transcription->forceFill(['status' => ConversationAttachmentTranscription::STATUS_PENDING,
                    'error_message' => null, 'processed_at' => null])->save();
            }
            ProcessConversationAudioTranscription::dispatch($attachment->id, $force);
        }

        return response()->json(['status' => $transcription->status,
            'transcript' => $transcription->status === ConversationAttachmentTranscription::STATUS_COMPLETED
                ? $transcription->transcript : null]);
    }
}
