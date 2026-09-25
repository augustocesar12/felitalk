<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessConversationAttachmentOcr;
use App\Jobs\ProcessConversationSaleAnalysis;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentOcrResult;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Services\AI\ConversationAttachmentOcrService;
use App\Services\AI\ConversationSaleContextAiService;
use App\Services\Conversations\ConversationContextReportService;
use App\Services\Conversations\ConversationSaleItemExtractor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ConversationContextSearchController extends Controller
{
    public function __construct(
        private readonly ConversationSaleItemExtractor $saleItemExtractor,
        private readonly ConversationContextReportService $contextReportService,
        private readonly ConversationAttachmentOcrService $ocrService,
        private readonly ConversationSaleContextAiService $saleContextAiService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        $filters = $this->filters($request);
        $query = $this->buildFilteredConversationQuery($user->organization_id, $filters);

        $conversations = $query->paginate(20)->withQueryString();
        $matchSummaries = $this->buildMatchSummaries($conversations->getCollection(), $filters);
        $saleSummaries = $this->buildSaleSummaries($conversations->getCollection());
        $pageContextReport = $this->contextReportService->build($conversations->getCollection(), $saleSummaries);

        $allFilteredConversations = $this->buildFilteredConversationQuery($user->organization_id, $filters)->get();
        $allFilteredSaleSummaries = $this->buildSaleSummaries($allFilteredConversations);
        $contextReportTotals = $this->contextReportService->build($allFilteredConversations, $allFilteredSaleSummaries);
        $eligibleContextReportTotals = $this->contextReportService->eligibleOnly($contextReportTotals);

        $departments = Department::query()
            ->where('organization_id', $user->organization_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $ocrEnabled = (bool) config('services.openai.ocr_enabled', false);
        $ocrReady = $ocrEnabled && filled(config('services.openai.api_key'));

        return view('admin.conversation-context-search', [
            'conversations' => $conversations,
            'departments' => $departments,
            'filters' => $filters,
            'matchSummaries' => $matchSummaries,
            'saleSummaries' => $saleSummaries,
            'pageContextReport' => $pageContextReport,
            'contextReportTotals' => $contextReportTotals,
            'eligibleContextReportTotals' => $eligibleContextReportTotals,
            'ocrEnabled' => $ocrEnabled,
            'ocrReady' => $ocrReady,
        ]);
    }

    public function exportXls(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        $filters = $this->filters($request);
        $conversations = $this->buildFilteredConversationQuery($user->organization_id, $filters)->get();
        $matchSummaries = $this->buildMatchSummaries($conversations, $filters);
        $saleSummaries = $this->buildSaleSummaries($conversations);
        $contextReport = $this->contextReportService->build($conversations, $saleSummaries);

        $content = view('admin.conversation-context-search-export-xls', [
            'filters' => $filters,
            'conversations' => $conversations,
            'matchSummaries' => $matchSummaries,
            'saleSummaries' => $saleSummaries,
            'contextReport' => $contextReport,
            'generatedAt' => now(),
        ])->render();

        $filename = 'busca-contexto-completa-'.now()->format('Ymd-His').'.xls';

        return response($content, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function queueSaleAnalysisBatch(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);
        abort_unless($user->hasFeature('ai'), 403, 'Analise por IA indisponivel na licenca.');

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'force' => ['nullable', 'boolean'],
            'filters' => ['nullable', 'array'],
        ]);

        if (! $this->saleContextAiService->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'Analise de vendas por IA desativada ou sem OPENAI_API_KEY.',
            ], 422);
        }

        $filters = is_array($validated['filters'] ?? null)
            ? array_merge($this->filters($request), $validated['filters'])
            : $this->filters($request);

        $limit = isset($validated['limit']) && $validated['limit'] !== null
            ? (int) $validated['limit']
            : null;
        $force = (bool) ($validated['force'] ?? true);

        $conversationQuery = $this->buildFilteredConversationQuery($user->organization_id, $filters);

        if ($limit !== null) {
            $conversationQuery->limit($limit);
        }

        $conversations = $conversationQuery->get();
        // The analysis job is what determines whether a candidate contains a
        // confirmed sale. Pre-filtering through the rule summary discarded
        // unconfirmed candidates before the AI could inspect them.
        $candidateConversationIds = $conversations
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();

        if ($candidateConversationIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'Nenhum atendimento elegivel encontrado para analisar neste recorte.',
                'queued' => 0,
                'filtered_total' => $conversations->count(),
                'eligible_total' => 0,
            ]);
        }

        $batchKey = (string) Str::uuid();
        $conversationIds = [];
        $startedAt = now();

        foreach ($candidateConversationIds as $conversationId) {
            $conversationIds[] = (int) $conversationId;
            ProcessConversationSaleAnalysis::dispatch((int) $conversationId, $force);
        }

        Cache::put($this->saleAnalysisBatchCacheKey($batchKey), [
            'organization_id' => (int) $user->organization_id,
            'conversation_ids' => $conversationIds,
            'queued' => count($conversationIds),
            'force' => $force,
            'started_at' => $startedAt->toIso8601String(),
        ], now()->addHours(2));

        return response()->json([
            'success' => true,
            'message' => count($conversationIds).' atendimento(s) elegiveis enviados para analise de vendas por IA.',
            'batch_key' => $batchKey,
            'queued' => count($conversationIds),
            'filtered_total' => $conversations->count(),
            'eligible_total' => count($conversationIds),
        ]);
    }

    public function saleAnalysisBatchStatus(Request $request, string $batchKey): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        $payload = Cache::get($this->saleAnalysisBatchCacheKey($batchKey));

        if (! is_array($payload) || (int) ($payload['organization_id'] ?? 0) !== (int) $user->organization_id) {
            return response()->json([
                'success' => false,
                'message' => 'Lote de analise de vendas nao encontrado ou expirado.',
            ], 404);
        }

        $conversationIds = collect($payload['conversation_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values();

        $conversations = Conversation::query()
            ->with([
                'messages:id,conversation_id',
                'attachments:id,conversation_id',
                'attachments.ocrResult',
            ])
            ->whereIn('id', $conversationIds)
            ->get();

        $completed = 0;
        $startedAt = isset($payload['started_at']) ? Carbon::parse((string) $payload['started_at']) : null;

        foreach ($conversations as $conversation) {
            $isCompleted = $startedAt
                ? $this->saleContextAiService->hasFreshCachedSummaryGeneratedAfter($conversation, $startedAt)
                : $this->saleContextAiService->hasFreshCachedSummary($conversation);

            if ($isCompleted) {
                $completed++;
            }
        }

        $queued = (int) ($payload['queued'] ?? $conversationIds->count());
        $processing = max(0, $queued - $completed);
        $finished = $queued > 0 && $completed >= $queued;

        if ($finished) {
            Cache::forget($this->saleAnalysisBatchCacheKey($batchKey));
        }

        return response()->json([
            'success' => true,
            'batch_key' => $batchKey,
            'queued' => $queued,
            'finished' => $finished,
            'counts' => [
                'pending' => $processing,
                'processing' => 0,
                'completed' => $completed,
                'failed' => 0,
                'skipped' => 0,
                'processed' => $completed,
            ],
        ]);
    }

    public function queueOcrBatch(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);
        abort_unless($user->hasFeature('document_ocr'), 403, 'OCR indisponivel na licenca.');

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'reprocess' => ['nullable', 'boolean'],
        ]);

        if (! Schema::hasTable('conversation_attachment_ocr_results')) {
            return response()->json([
                'success' => false,
                'message' => 'Tabela de OCR ainda nao existe. Rode as migrations antes de processar.',
            ], 422);
        }

        if (! $this->ocrService->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'OCR OpenAI desativado ou sem OPENAI_API_KEY.',
            ], 422);
        }

        $limit = (int) ($validated['limit'] ?? 200);
        $reprocess = (bool) ($validated['reprocess'] ?? false);

        $attachments = ConversationAttachment::query()
            ->with('ocrResult')
            ->where('organization_id', $user->organization_id)
            ->where('direction', 'inbound')
            ->where(function (Builder $query) {
                $query->where('media_type', 'image')
                    ->orWhere(function (Builder $documentQuery) {
                        $documentQuery
                            ->where('media_type', 'document')
                            ->where('mime_type', 'like', 'application/pdf%');
                    });
            })
            ->when(! $reprocess, fn (Builder $query) => $query->whereDoesntHave('ocrResult'))
            ->latest('id')
            ->limit($limit)
            ->get()
            ->filter(fn (ConversationAttachment $attachment) => $this->ocrService->isEligible($attachment))
            ->values();

        if ($attachments->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'Nenhum anexo elegivel pendente para OCR.',
                'queued' => 0,
            ]);
        }

        $batchKey = (string) Str::uuid();
        $attachmentIds = [];

        foreach ($attachments as $attachment) {
            $attachmentIds[] = (int) $attachment->id;

            ConversationAttachmentOcrResult::query()->firstOrCreate(
                ['conversation_attachment_id' => $attachment->id],
                [
                    'organization_id' => $attachment->organization_id,
                    'conversation_id' => $attachment->conversation_id,
                    'conversation_message_id' => $attachment->conversation_message_id,
                    'provider' => 'openai',
                    'status' => ConversationAttachmentOcrResult::STATUS_PENDING,
                ]
            );

            ProcessConversationAttachmentOcr::dispatch($attachment->id, $reprocess);
        }

        Cache::put($this->ocrBatchCacheKey($batchKey), [
            'organization_id' => (int) $user->organization_id,
            'attachment_ids' => $attachmentIds,
            'queued' => count($attachmentIds),
            'reprocess' => $reprocess,
            'started_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        return response()->json([
            'success' => true,
            'message' => count($attachmentIds).' anexo(s) enviados para a fila OCR.',
            'batch_key' => $batchKey,
            'queued' => count($attachmentIds),
        ]);
    }

    public function ocrBatchStatus(Request $request, string $batchKey): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        $payload = Cache::get($this->ocrBatchCacheKey($batchKey));

        if (! is_array($payload) || (int) ($payload['organization_id'] ?? 0) !== (int) $user->organization_id) {
            return response()->json([
                'success' => false,
                'message' => 'Lote OCR nao encontrado ou expirado.',
            ], 404);
        }

        $attachmentIds = collect($payload['attachment_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values();

        $countsByStatus = ConversationAttachmentOcrResult::query()
            ->whereIn('conversation_attachment_id', $attachmentIds)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $queued = (int) ($payload['queued'] ?? $attachmentIds->count());
        $pending = (int) ($countsByStatus[ConversationAttachmentOcrResult::STATUS_PENDING] ?? 0);
        $processing = (int) ($countsByStatus[ConversationAttachmentOcrResult::STATUS_PROCESSING] ?? 0);
        $completed = (int) ($countsByStatus[ConversationAttachmentOcrResult::STATUS_COMPLETED] ?? 0);
        $failed = (int) ($countsByStatus[ConversationAttachmentOcrResult::STATUS_FAILED] ?? 0);
        $skipped = (int) ($countsByStatus[ConversationAttachmentOcrResult::STATUS_SKIPPED] ?? 0);
        $processed = $completed + $failed + $skipped;
        $finished = $queued > 0 && ($pending + $processing) === 0 && $processed >= $queued;

        if ($finished) {
            Cache::forget($this->ocrBatchCacheKey($batchKey));
        }

        return response()->json([
            'success' => true,
            'batch_key' => $batchKey,
            'queued' => $queued,
            'finished' => $finished,
            'counts' => [
                'pending' => $pending,
                'processing' => $processing,
                'completed' => $completed,
                'failed' => $failed,
                'skipped' => $skipped,
                'processed' => $processed,
            ],
        ]);
    }

    /**
     * @return array{
     *     context:string,status:string,department_id:string,date_from:string,date_to:string,
     *     direction:string,has_inbound_attachment:bool,attachment_type:string,ocr_status:string,pix_receipt:bool,has_sale_items:bool
     * }
     */
    private function filters(Request $request): array
    {
        return [
            'context' => trim((string) $request->query('context', '')),
            'status' => (string) $request->query('status', ''),
            'department_id' => (string) $request->query('department_id', ''),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'direction' => (string) $request->query('direction', ''),
            'has_inbound_attachment' => $request->boolean('has_inbound_attachment'),
            'attachment_type' => (string) $request->query('attachment_type', ''),
            'ocr_status' => (string) $request->query('ocr_status', ''),
            'pix_receipt' => $request->boolean('pix_receipt'),
            'has_sale_items' => $request->boolean('has_sale_items'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            ->when(
                $filters['status'] !== '',
                fn (Builder $builder) => $builder->where('status', $filters['status'])
            )
            ->when(
                $filters['department_id'] !== '',
                fn (Builder $builder) => $builder->where('current_department_id', (int) $filters['department_id'])
            )
            ->when(
                $this->hasFilledFilterValue($filters, 'date_from'),
                fn (Builder $builder) => $builder->whereDate('last_message_at', '>=', $filters['date_from'])
            )
            ->when(
                $this->hasFilledFilterValue($filters, 'date_to'),
                fn (Builder $builder) => $builder->whereDate('last_message_at', '<=', $filters['date_to'])
            );

        if ($filters['context'] !== '') {
            foreach ($this->searchTerms((string) $filters['context']) as $term) {
                $normalizedTerm = $this->normalizeSearchText($term);

                $query->where(function (Builder $nested) use ($term, $normalizedTerm, $filters) {
                    $nested
                        ->whereHas('messages', function (Builder $messageQuery) use ($term, $filters) {
                            $messageQuery
                                ->whereNull('deleted_at')
                                ->where('body', 'like', '%'.$term.'%')
                                ->when(
                                    in_array($filters['direction'], ['inbound', 'outbound'], true),
                                    fn (Builder $builder) => $builder->where('direction', $filters['direction'])
                                );
                        })
                        ->orWhereHas('attachments.ocrResult', function (Builder $ocrQuery) use ($normalizedTerm) {
                            $ocrQuery
                                ->where('status', ConversationAttachmentOcrResult::STATUS_COMPLETED)
                                ->where('searchable_text', 'like', '%'.$normalizedTerm.'%');
                        })
                        ->orWhereHas('attachments.transcription', function (Builder $transcriptionQuery) use ($normalizedTerm) {
                            $transcriptionQuery
                                ->where('status', ConversationAttachmentTranscription::STATUS_COMPLETED)
                                ->where('searchable_text', 'like', '%'.$normalizedTerm.'%');
                        });
                });
            }
        }

        if ($filters['has_inbound_attachment']) {
            $query->whereHas('attachments', fn (Builder $builder) => $builder->where('direction', 'inbound'));
        }

        if ($filters['attachment_type'] !== '') {
            $query->whereHas('attachments', function (Builder $builder) use ($filters) {
                $builder
                    ->where('direction', 'inbound')
                    ->where('media_type', $filters['attachment_type']);
            });
        }

        if ($filters['ocr_status'] !== '') {
            $query->whereHas('attachments.ocrResult', fn (Builder $builder) => $builder->where('status', $filters['ocr_status']));
        }

        if ($filters['pix_receipt']) {
            $query->whereHas('attachments.ocrResult', function (Builder $builder) {
                $builder
                    ->where('status', ConversationAttachmentOcrResult::STATUS_COMPLETED)
                    ->where('searchable_text', 'like', '%pix%')
                    ->where('searchable_text', 'like', '%comprovante%');
            });
        }

        if ($filters['has_sale_items']) {
            $query->whereHas('messages', function (Builder $builder) {
                $builder
                    ->whereNull('deleted_at')
                    ->where('direction', 'inbound')
                    ->whereIn('sender_type', ['contact', 'requester'])
                    ->where(function (Builder $nested) {
                        $nested->where('body', 'like', '%mesa%')
                            ->orWhere('body', 'like', '%mesas%')
                            ->orWhere('body', 'like', '%cadeira%')
                            ->orWhere('body', 'like', '%cadeiras%')
                            ->orWhere('body', 'like', '%bing%')
                            ->orWhere('body', 'like', '%cartela%');
                    });
            });
        }
    }

    /**
     * @param  Collection<int, Conversation>  $conversations
     * @param  array<string, mixed>  $filters
     * @return array<int, array{source:string,text:string,meta:?string}>
     */
    private function buildMatchSummaries(Collection $conversations, array $filters): array
    {
        $summaries = [];

        foreach ($conversations as $conversation) {
            $summaries[$conversation->id] = $this->matchSummary($conversation, $filters);
        }

        return $summaries;
    }

    /**
     * @param  Collection<int, Conversation>  $conversations
     * @return array<int, array{items: array<string, int>, summary: string, evidence: array<int, string>, source: string}>
     */
    private function buildSaleSummaries(Collection $conversations): array
    {
        $summaries = [];

        foreach ($conversations as $conversation) {
            $cachedAiSummary = $this->saleContextAiService->cachedSummary($conversation);

            if ($cachedAiSummary !== null) {
                $summaries[$conversation->id] = $cachedAiSummary;

                continue;
            }

            // Search/reporting surfaces show items detected in customer messages,
            // even before payment confirmation. AI reconciliation keeps using
            // the extractor's stricter confirmed-only default.
            $fallback = $this->saleItemExtractor->extractFromConversation($conversation, includeUnconfirmed: true);
            $summaries[$conversation->id] = [
                ...$fallback,
                'purchases' => $fallback['items'] !== []
                    ? [[
                        'label' => 'Compra 1',
                        'items' => $fallback['items'],
                        'summary' => $fallback['summary'],
                        'evidence' => $fallback['evidence'],
                        'status' => 'detected',
                    ]]
                    : [],
                'source' => 'rules',
            ];

            $this->saleContextAiService->refreshIfStale($conversation);
        }

        return $summaries;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{source:string,text:string,meta:?string}
     */
    private function matchSummary(Conversation $conversation, array $filters): array
    {
        $messageQuery = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->whereNull('deleted_at')
            ->when(
                in_array($filters['direction'], ['inbound', 'outbound'], true),
                fn (Builder $builder) => $builder->where('direction', $filters['direction'])
            );

        foreach ($this->searchTerms((string) $filters['context']) as $term) {
            $messageQuery->where('body', 'like', '%'.$term.'%');
        }

        $matchedMessage = $filters['context'] !== ''
            ? $messageQuery->latest('id')->first()
            : null;

        if ($matchedMessage) {
            return [
                'source' => 'Mensagem',
                'text' => $this->snippet((string) $matchedMessage->body),
                'meta' => ($matchedMessage->direction === 'inbound' ? 'Cliente' : 'Atendente/sistema')
                    .' - '.($matchedMessage->created_at?->format('d/m/Y H:i') ?? '-'),
            ];
        }

        $ocrQuery = ConversationAttachmentOcrResult::query()
            ->with('attachment')
            ->where('conversation_id', $conversation->id)
            ->where('status', ConversationAttachmentOcrResult::STATUS_COMPLETED);

        foreach ($this->searchTerms((string) $filters['context']) as $term) {
            $ocrQuery->where('searchable_text', 'like', '%'.$this->normalizeSearchText($term).'%');
        }

        if ($filters['pix_receipt']) {
            $ocrQuery
                ->where('searchable_text', 'like', '%pix%')
                ->where('searchable_text', 'like', '%comprovante%');
        }

        $matchedOcr = $ocrQuery->latest('id')->first();

        if ($matchedOcr) {
            return [
                'source' => 'OCR do anexo',
                'text' => $this->snippet((string) $matchedOcr->raw_text),
                'meta' => ($matchedOcr->attachment?->display_name ?: 'Anexo')
                    .' - '.($matchedOcr->processed_at?->format('d/m/Y H:i') ?? '-'),
            ];
        }

        $transcriptionQuery = ConversationAttachmentTranscription::query()
            ->with('attachment')
            ->where('conversation_id', $conversation->id)
            ->where('status', ConversationAttachmentTranscription::STATUS_COMPLETED);

        foreach ($this->searchTerms((string) $filters['context']) as $term) {
            $transcriptionQuery->where(
                'searchable_text',
                'like',
                '%'.$this->normalizeSearchText($term).'%'
            );
        }

        $matchedTranscription = $filters['context'] !== ''
            ? $transcriptionQuery->latest('id')->first()
            : null;

        if ($matchedTranscription) {
            return [
                'source' => 'Transcricao de audio',
                'text' => $this->snippet((string) $matchedTranscription->transcript),
                'meta' => ($matchedTranscription->attachment?->display_name ?: 'Audio')
                    .' - '.($matchedTranscription->processed_at?->format('d/m/Y H:i') ?? '-'),
            ];
        }

        return [
            'source' => 'Atendimento',
            'text' => $this->snippet((string) ($conversation->last_message ?: 'Sem trecho destacado.')),
            'meta' => $conversation->last_message_at?->format('d/m/Y H:i'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function searchTerms(string $value): array
    {
        return collect(preg_split('/\s+/', trim($value)) ?: [])
            ->map(fn (string $term) => trim($term))
            ->filter(fn (string $term) => $term !== '')
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }

    private function normalizeSearchText(string $value): string
    {
        return Str::of($value)
            ->ascii()
            ->lower()
            ->trim()
            ->toString();
    }

    private function snippet(string $text): string
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', $text));

        return $normalized !== ''
            ? Str::limit($normalized, 260)
            : 'Sem texto extraido.';
    }

    private function ocrBatchCacheKey(string $batchKey): string
    {
        return 'conversation-context-search:ocr-batch:'.$batchKey;
    }

    private function saleAnalysisBatchCacheKey(string $batchKey): string
    {
        return 'conversation-context-search:sale-analysis-batch:'.$batchKey;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildFilteredConversationQuery(int $organizationId, array $filters): Builder
    {
        $query = Conversation::query()
            ->with([
                'contact',
                'currentDepartment',
                'assignedUser',
                'requesterUser',
                'attachments' => fn ($attachmentQuery) => $attachmentQuery
                    ->where('direction', 'inbound')
                    ->latest('id'),
                'attachments.ocrResult',
                'attachments.transcription',
            ])
            ->where('organization_id', $organizationId)
            ->withMax('messages', 'id')
            ->orderByDesc('messages_max_id')
            ->orderByDesc('id');

        $this->applyFilters($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function hasFilledFilterValue(array $filters, string $key): bool
    {
        $value = $filters[$key] ?? null;

        return is_string($value) ? trim($value) !== '' : ! is_null($value);
    }
}
