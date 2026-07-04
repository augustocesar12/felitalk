<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationAttachmentOcrResult;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Services\Conversations\ConversationContextReportService;
use App\Services\Conversations\ConversationSaleItemExtractor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ConversationContextSearchController extends Controller
{
    public function __construct(
        private readonly ConversationSaleItemExtractor $saleItemExtractor,
        private readonly ConversationContextReportService $contextReportService,
    ) {
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        $filters = $this->filters($request);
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
            ])
            ->where('organization_id', $user->organization_id)
            ->withMax('messages', 'id')
            ->orderByDesc('messages_max_id')
            ->orderByDesc('id');

        $this->applyFilters($query, $filters);

        $conversations = $query->paginate(20)->withQueryString();
        $matchSummaries = $this->buildMatchSummaries($conversations->getCollection(), $filters);
        $saleSummaries = $this->buildSaleSummaries($conversations->getCollection());
        $contextReport = $this->contextReportService->build($conversations->getCollection());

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
            'contextReport' => $contextReport,
            'ocrEnabled' => $ocrEnabled,
            'ocrReady' => $ocrReady,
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
     * @param array<string, mixed> $filters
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
                $filters['date_from'] !== '',
                fn (Builder $builder) => $builder->whereDate('last_message_at', '>=', $filters['date_from'])
            )
            ->when(
                $filters['date_to'] !== '',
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
                                ->where('body', 'like', '%' . $term . '%')
                                ->when(
                                    in_array($filters['direction'], ['inbound', 'outbound'], true),
                                    fn (Builder $builder) => $builder->where('direction', $filters['direction'])
                                );
                        })
                        ->orWhereHas('attachments.ocrResult', function (Builder $ocrQuery) use ($normalizedTerm) {
                            $ocrQuery
                                ->where('status', ConversationAttachmentOcrResult::STATUS_COMPLETED)
                                ->where('searchable_text', 'like', '%' . $normalizedTerm . '%');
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
     * @param Collection<int, Conversation> $conversations
     * @param array<string, mixed> $filters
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
     * @param Collection<int, Conversation> $conversations
     * @return array<int, array{items: array<string, int>, summary: string, evidence: array<int, string>}>
     */
    private function buildSaleSummaries(Collection $conversations): array
    {
        $summaries = [];

        foreach ($conversations as $conversation) {
            $summaries[$conversation->id] = $this->saleItemExtractor->extractFromConversation($conversation);
        }

        return $summaries;
    }

    /**
     * @param array<string, mixed> $filters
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
            $messageQuery->where('body', 'like', '%' . $term . '%');
        }

        $matchedMessage = $filters['context'] !== ''
            ? $messageQuery->latest('id')->first()
            : null;

        if ($matchedMessage) {
            return [
                'source' => 'Mensagem',
                'text' => $this->snippet((string) $matchedMessage->body),
                'meta' => ($matchedMessage->direction === 'inbound' ? 'Cliente' : 'Atendente/sistema')
                    . ' - ' . ($matchedMessage->created_at?->format('d/m/Y H:i') ?? '-'),
            ];
        }

        $ocrQuery = ConversationAttachmentOcrResult::query()
            ->with('attachment')
            ->where('conversation_id', $conversation->id)
            ->where('status', ConversationAttachmentOcrResult::STATUS_COMPLETED);

        foreach ($this->searchTerms((string) $filters['context']) as $term) {
            $ocrQuery->where('searchable_text', 'like', '%' . $this->normalizeSearchText($term) . '%');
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
                    . ' - ' . ($matchedOcr->processed_at?->format('d/m/Y H:i') ?? '-'),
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
}
