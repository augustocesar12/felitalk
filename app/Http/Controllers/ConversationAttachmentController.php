<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\ConversationAttachmentTranscription;
use App\Models\Department;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\User;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\View\View;

class ConversationAttachmentController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly DepartmentHierarchyService $departmentHierarchyService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly ConversationAudioTranscriptionService $transcriptionService,
    ) {
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user, 403);
        abort_unless($user->canAccessAttachmentPortal(), 403);

        $visibleDepartmentIds = $this->departmentHierarchyService->visibleDepartmentIdsForUser($user, $user->organization_id);

        $baseQuery = ConversationAttachment::query()
            ->with([
                'department',
                'conversation.contact',
                'message.senderUser',
            ])
            ->where('organization_id', $user->organization_id)
            ->when(
                $visibleDepartmentIds !== [],
                fn (Builder $query) => $query->whereIn('department_id', $visibleDepartmentIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            );

        $filters = [
            'media_type' => (string) $request->query('media_type', ''),
            'department_id' => (string) $request->query('department_id', ''),
            'sender_user_id' => (string) $request->query('sender_user_id', ''),
            'search' => trim((string) $request->query('search', '')),
            'contact_name' => trim((string) $request->query('contact_name', '')),
            'contact_phone' => trim((string) $request->query('contact_phone', '')),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
        ];

        $this->applyFilters($baseQuery, $filters);

        $attachments = (clone $baseQuery)
            ->latest('id')
            ->get();

        $statsQuery = clone $baseQuery;
        $totals = [
            'count' => (clone $statsQuery)->count(),
            'size' => (int) ((clone $statsQuery)->sum('file_size') ?: 0),
            'images' => (clone $statsQuery)->where('media_type', 'image')->count(),
            'documents' => (clone $statsQuery)->where('media_type', 'document')->count(),
        ];

        $departments = Department::query()
            ->where('organization_id', $user->organization_id)
            ->when(
                $visibleDepartmentIds !== [],
                fn (Builder $query) => $query->whereIn('id', $visibleDepartmentIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            )
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $senders = User::query()
            ->where('organization_id', $user->organization_id)
            ->orderBy('name')
            ->get();

        return view('conversations.attachments.index', [
            'attachments' => $attachments,
            'departments' => $departments,
            'senders' => $senders,
            'filters' => $filters,
            'totals' => $totals,
        ]);
    }

    public function show(Request $request, Conversation $conversation, ConversationAttachment $attachment): Response
    {
        abort_unless($request->user(), 403);
        abort_unless($attachment->conversation_id === $conversation->id, 404);
        abort_unless(
            $request->user()->organization_id === $attachment->organization_id,
            403
        );
        abort_unless(
            $this->attachmentService->canUserViewAttachment($request->user(), $attachment, $this->departmentHierarchyService),
            403
        );

        $attachment = $this->attachmentService->ensureDecryptedContent($attachment);

        $disk = Storage::disk($attachment->storage_disk);
        abort_unless($disk->exists($attachment->storage_path), 404);

        $stream = $disk->readStream($attachment->storage_path);
        abort_unless(is_resource($stream), 404);

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response()->stream(function () use ($stream) {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'Content-Length' => (string) $disk->size($attachment->storage_path),
            'Content-Disposition' => sprintf('%s; filename="%s"', $disposition, addslashes($attachment->display_name)),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function queueTranscription(
        Request $request,
        Conversation $conversation,
        ConversationAttachment $attachment,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user, 403);
        abort_unless($attachment->conversation_id === $conversation->id, 404);
        abort_unless($user->organization_id === $attachment->organization_id, 403);
        abort_unless(! $user->isViewer(), 403);
        abort_unless(
            $this->attachmentService->canUserViewAttachment($user, $attachment, $this->departmentHierarchyService),
            403
        );

        if (! $this->transcriptionService->isConfigured()) {
            return back()->with('error', 'A transcrição de áudio está indisponível. Avise o administrador do sistema.');
        }

        if (! $this->transcriptionService->isEligible($attachment) || $attachment->direction !== 'inbound') {
            return back()->with('error', 'Este arquivo não pode ser transcrito. Verifique se é um áudio válido e está dentro do limite de tamanho.');
        }

        $transcription = ConversationAttachmentTranscription::query()->firstOrCreate(
            ['conversation_attachment_id' => $attachment->id],
            [
                'organization_id' => $attachment->organization_id,
                'conversation_id' => $attachment->conversation_id,
                'conversation_message_id' => $attachment->conversation_message_id,
                'provider' => 'openai',
                'status' => ConversationAttachmentTranscription::STATUS_PENDING,
            ]
        );

        $staleAfterMinutes = max(1, (int) config('services.openai.transcription_stale_after_minutes', 5));
        $isStale = $transcription->updated_at?->lte(now()->subMinutes($staleAfterMinutes)) ?? false;

        Log::channel('transcriptions')->info('Manual audio transcription requested.', [
            'attachment_id' => $attachment->id,
            'transcription_id' => $transcription->id,
            'conversation_id' => $conversation->id,
            'organization_id' => $attachment->organization_id,
            'user_id' => $user->id,
            'current_status' => $transcription->status,
            'was_recently_created' => $transcription->wasRecentlyCreated,
            'is_stale' => $isStale,
            'queue_connection' => config('queue.default'),
        ]);

        if (in_array($transcription->status, [
            ConversationAttachmentTranscription::STATUS_PENDING,
            ConversationAttachmentTranscription::STATUS_PROCESSING,
        ], true) && ! $transcription->wasRecentlyCreated && ! $isStale) {
            return back()->with('info', 'Este áudio já está na fila de transcrição. Aguarde alguns instantes.');
        }

        if ($transcription->status === ConversationAttachmentTranscription::STATUS_COMPLETED) {
            return back()->with('info', 'Este áudio já foi transcrito.');
        }

        if (! $transcription->wasRecentlyCreated) {
            $transcription->forceFill([
                'status' => ConversationAttachmentTranscription::STATUS_PENDING,
                'error_message' => null,
                'processed_at' => null,
            ])->save();
        }

        ProcessConversationAudioTranscription::dispatch($attachment->id, true);

        Log::channel('transcriptions')->info('Manual audio transcription job dispatched.', [
            'attachment_id' => $attachment->id,
            'transcription_id' => $transcription->id,
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'requeued_stale_result' => $isStale,
            'queue_connection' => config('queue.default'),
        ]);

        return back()->with('success', 'Áudio enviado para transcrição. O texto aparecerá abaixo do áudio quando estiver pronto.');
    }

    /**
     * @param array{media_type:string,department_id:string,sender_user_id:string,search:string,contact_name:string,contact_phone:string,date_from:string,date_to:string} $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            ->when(
                $filters['media_type'] !== '',
                fn (Builder $builder) => $builder->where('media_type', $filters['media_type'])
            )
            ->when(
                $filters['department_id'] !== '',
                fn (Builder $builder) => $builder->where('department_id', (int) $filters['department_id'])
            )
            ->when(
                $filters['sender_user_id'] !== '',
                fn (Builder $builder) => $builder->whereHas('message', fn (Builder $messageQuery) => $messageQuery->where('sender_user_id', (int) $filters['sender_user_id']))
            )
            ->when(
                ($filters['contact_name'] ?? '') !== '',
                fn (Builder $builder) => $builder->whereHas('conversation.contact', fn (Builder $contactQuery) => $contactQuery->where('name', 'like', '%' . $filters['contact_name'] . '%'))
            )
            ->when(
                ($filters['contact_phone'] ?? '') !== '',
                fn (Builder $builder) => $builder->whereHas('conversation.contact', fn (Builder $contactQuery) => $contactQuery->where('phone', 'like', '%' . $filters['contact_phone'] . '%'))
            )
            ->when(
                $filters['date_from'] !== '',
                fn (Builder $builder) => $builder->whereDate('created_at', '>=', $filters['date_from'])
            )
            ->when(
                $filters['date_to'] !== '',
                fn (Builder $builder) => $builder->whereDate('created_at', '<=', $filters['date_to'])
            )
            ->when(
                $filters['search'] !== '',
                function (Builder $builder) use ($filters) {
                    $term = $filters['search'];

                    $builder->where(function (Builder $nested) use ($term) {
                        $nested->where('display_name', 'like', '%' . $term . '%')
                            ->orWhere('original_name', 'like', '%' . $term . '%')
                            ->orWhereHas('conversation.contact', function (Builder $contactQuery) use ($term) {
                                $contactQuery->where('name', 'like', '%' . $term . '%')
                                    ->orWhere('phone', 'like', '%' . $term . '%');
                            });
                    });
                }
            );
    }
}
