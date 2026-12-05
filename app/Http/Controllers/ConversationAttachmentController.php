<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Models\Department;
use App\Models\User;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\Storage\AttachmentStorageService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use App\Services\WhatsApp\FiscalDocumentPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ConversationAttachmentController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly DepartmentHierarchyService $departmentHierarchyService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly ConversationAudioTranscriptionService $transcriptionService,
        private readonly AttachmentStorageService $storageService,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizePortal($request);

        $visibleDepartmentIds = $this->departmentHierarchyService->visibleDepartmentIdsForUser($user, $user->organization_id);

        $baseQuery = $this->visibleAttachmentsQuery($user->organization_id, $visibleDepartmentIds);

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

        $stats = (clone $baseQuery)
            ->selectRaw('COUNT(*) as aggregate_count')
            ->selectRaw('COALESCE(SUM(file_size), 0) as aggregate_size')
            ->selectRaw("SUM(CASE WHEN media_type = 'image' THEN 1 ELSE 0 END) as aggregate_images")
            ->selectRaw("SUM(CASE WHEN media_type = 'document' THEN 1 ELSE 0 END) as aggregate_documents")
            ->first();

        $totals = [
            'count' => (int) ($stats?->aggregate_count ?? 0),
            'size' => (int) ($stats?->aggregate_size ?? 0),
            'images' => (int) ($stats?->aggregate_images ?? 0),
            'documents' => (int) ($stats?->aggregate_documents ?? 0),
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
            'departments' => $departments,
            'senders' => $senders,
            'filters' => $filters,
            'totals' => $totals,
            'storageQuota' => $this->attachmentService->quotaSnapshot((int) $user->organization_id),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $user = $this->authorizePortal($request);

        $visibleDepartmentIds = $this->departmentHierarchyService->visibleDepartmentIdsForUser($user, $user->organization_id);
        $query = $this->visibleAttachmentsQuery($user->organization_id, $visibleDepartmentIds);
        $recordsTotal = (clone $query)->count();

        $filters = [
            'media_type' => (string) $request->query('media_type', ''),
            'department_id' => (string) $request->query('department_id', ''),
            'sender_user_id' => (string) $request->query('sender_user_id', ''),
            'search' => trim((string) $request->query('filter_search', '')),
            'contact_name' => trim((string) $request->query('contact_name', '')),
            'contact_phone' => trim((string) $request->query('contact_phone', '')),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
        ];
        $this->applyFilters($query, $filters);

        $dataTableSearch = trim((string) $request->input('search.value', ''));
        if ($dataTableSearch !== '') {
            $this->applySearch($query, $dataTableSearch);
        }

        $recordsFiltered = (clone $query)->count();
        $length = min(max((int) $request->input('length', 15), 1), 100);
        $start = max((int) $request->input('start', 0), 0);

        $orderColumns = [
            0 => 'display_name',
            3 => 'created_at',
        ];
        $orderColumn = $orderColumns[(int) $request->input('order.0.column', 3)] ?? 'id';
        $orderDirection = strtolower((string) $request->input('order.0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $attachments = $query
            ->with(['department:id,name', 'conversation.contact:id,name,phone', 'message.senderUser:id,name'])
            ->orderBy($orderColumn, $orderDirection)
            ->orderBy('id', 'desc')
            ->offset($start)
            ->limit($length)
            ->get();

        return response()->json([
            'draw' => (int) $request->input('draw', 0),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $attachments->map(function (ConversationAttachment $attachment) {
                return [
                    'file' => view('conversations.attachments.partials.file-cell', [
                        'attachment' => $attachment,
                        'formattedSize' => $this->formatBytes((int) $attachment->file_size),
                    ])->render(),
                    'client' => view('conversations.attachments.partials.client-cell', compact('attachment'))->render(),
                    'context' => view('conversations.attachments.partials.context-cell', compact('attachment'))->render(),
                    'movement' => view('conversations.attachments.partials.movement-cell', compact('attachment'))->render(),
                    'actions' => view('conversations.attachments.partials.actions-cell', compact('attachment'))->render(),
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, Conversation $conversation, ConversationAttachment $attachment): Response
    {
        abort_unless($request->user(), 403);
        abort_unless($request->user()->hasFeature('attachments'), 403);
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

        abort_unless($this->storageService->exists($attachment), 404);

        $disposition = $request->boolean('download') || FiscalDocumentPolicy::requiresDownload($attachment->mime_type, $attachment->display_name)
            ? 'attachment' : 'inline';
        if ($this->storageService->usesPresignedDelivery($attachment)) {
            $expiresAt = now()->addMinutes(min(5, max(2, (int) config('attachments.temporary_url_minutes', 3))));
            $url = $this->storageService->temporaryUrl($attachment, $expiresAt, [
                'ResponseContentType' => $attachment->mime_type ?: 'application/octet-stream',
                'ResponseContentDisposition' => sprintf('%s; filename="%s"', $disposition, addslashes($attachment->display_name)),
            ]);

            return redirect()->away($url);
        }

        $disk = $this->storageService->diskFor($attachment);
        if (config('filesystems.disks.'.$attachment->storage_disk.'.driver') === 'local') {
            // BinaryFileResponse supports Range requests for audio/video seek.
            return response()->file($disk->path($attachment->storage_path), [
                'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ])->setContentDisposition($disposition, $attachment->display_name);
        }

        $stream = $disk->readStream($attachment->storage_path);
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'Content-Length' => (string) $this->storageService->size($attachment),
            'Content-Disposition' => sprintf('%s; filename="%s"', $disposition, addslashes($attachment->display_name)),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function gallery(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->organization_id === $conversation->organization_id, 403);
        abort_unless($this->permissionService->canView($user, $conversation), 403);
        $filters = $request->validate([
            'media_type' => ['nullable', 'in:image,document,audio,video'],
            'direction' => ['nullable', 'in:inbound,outbound'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $departments = $this->departmentHierarchyService->visibleDepartmentIdsForUser($user, $user->organization_id);
        $query = $this->departmentHierarchyService->canViewFullCurrentHistory($conversation, $user)
            ? ConversationAttachment::query()->where('organization_id', $user->organization_id)
            : $this->visibleAttachmentsQuery($user->organization_id, $departments);
        $attachments = $query->where('conversation_id', $conversation->id)
            ->when($filters['media_type'] ?? null, fn ($query, $type) => $query->where('media_type', $type))
            ->when($filters['direction'] ?? null, fn ($query, $direction) => $query->where('direction', $direction))
            ->with(['message.senderUser', 'transcription', 'ocrResult'])
            ->latest('id')->paginate(12);

        return response()->json([
            'html' => view('conversations.attachments.partials.gallery-page', [
                'attachments' => $attachments,
                'showTranscriptions' => $user->hasFeature('audio_transcription'),
                'showOcr' => $user->hasFeature('document_ocr'),
            ])->render(),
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
        abort_unless($user->hasFeature('audio_transcription'), 403, 'Transcrição de áudio indisponível na licença.');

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
            'queue' => config('services.openai.transcription_queue', 'transcriptions'),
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
            'queue' => config('services.openai.transcription_queue', 'transcriptions'),
        ]);

        return back()->with('success', 'Áudio enviado para transcrição. O texto aparecerá abaixo do áudio quando estiver pronto.');
    }

    /**
     * @param  array{media_type:string,department_id:string,sender_user_id:string,search:string,contact_name:string,contact_phone:string,date_from:string,date_to:string}  $filters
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
                fn (Builder $builder) => $builder->whereHas('conversation.contact', fn (Builder $contactQuery) => $contactQuery->where('name', 'like', '%'.$filters['contact_name'].'%'))
            )
            ->when(
                ($filters['contact_phone'] ?? '') !== '',
                fn (Builder $builder) => $builder->whereHas('conversation.contact', fn (Builder $contactQuery) => $contactQuery->where('phone', 'like', '%'.$filters['contact_phone'].'%'))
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
                fn (Builder $builder) => $this->applySearch($builder, $filters['search'])
            );
    }

    private function visibleAttachmentsQuery(int $organizationId, array $visibleDepartmentIds): Builder
    {
        return ConversationAttachment::query()
            ->where('organization_id', $organizationId)
            ->when(
                $visibleDepartmentIds !== [],
                fn (Builder $query) => $query->whereIn('department_id', $visibleDepartmentIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            );
    }

    private function authorizePortal(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user, 403);
        abort_unless($user->hasFeature('attachments'), 403);
        abort_unless($user->canAccessAttachmentPortal(), 403);

        return $user;
    }

    private function applySearch(Builder $query, string $term): void
    {
        $query->where(function (Builder $nested) use ($term) {
            $nested->where('display_name', 'like', '%'.$term.'%')
                ->orWhere('original_name', 'like', '%'.$term.'%')
                ->orWhere('mime_type', 'like', '%'.$term.'%')
                ->orWhereHas('department', fn (Builder $departmentQuery) => $departmentQuery->where('name', 'like', '%'.$term.'%'))
                ->orWhereHas('message.senderUser', fn (Builder $userQuery) => $userQuery->where('name', 'like', '%'.$term.'%'))
                ->orWhereHas('conversation.contact', function (Builder $contactQuery) use ($term) {
                    $contactQuery->where('name', 'like', '%'.$term.'%')
                        ->orWhere('phone', 'like', '%'.$term.'%');
                });
        });
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / 1024 / 1024 / 1024, 1, ',', '.').' GB';
        }

        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / 1024 / 1024, 1, ',', '.').' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, ',', '.').' KB';
        }

        return $bytes.' B';
    }
}
