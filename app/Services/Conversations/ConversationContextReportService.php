<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentOcrResult;
use Illuminate\Support\Collection;

class ConversationContextReportService
{
    private const ITEM_PRICES = [
        'mesa' => 60.00,
        'cadeira' => 20.00,
        'bingao' => 20.00,
    ];

    public function __construct(
        private readonly ConversationSaleItemExtractor $saleItemExtractor,
    ) {}

    /**
     * @param  Collection<int, Conversation>  $conversations
     * @param  array<int, array{items: array<string, int>, summary: string, evidence: array<int, string>, source?: string}>  $saleSummaries
     * @return array{
     *     totals: array{
     *         conversations:int,
     *         conversations_with_items:int,
     *         attachments:int,
     *         ocr_completed:int,
     *         receipts:int,
     *         amount:float,
     *         items:array<string,int>,
     *         payment_statuses:array<string,int>,
     *         payment_status_amounts:array<string,array{count:int,expected_amount:float,paid_amount:float,difference_amount:float}>
     *     },
     *     rows: array<int, array<string, mixed>>,
     *     rows_by_status: array<string, array<int, array<string, mixed>>>
     * }
     */
    public function build(Collection $conversations, array $saleSummaries = []): array
    {
        $rows = [];
        $rowsByStatus = [
            'matched' => [],
            'overpaid' => [],
            'divergent' => [],
            'missing_payment' => [],
            'no_items' => [],
        ];
        $totals = [
            'conversations' => $conversations->count(),
            'conversations_with_items' => 0,
            'attachments' => 0,
            'ocr_completed' => 0,
            'receipts' => 0,
            'amount' => 0.0,
            'items' => [
                'mesa' => 0,
                'cadeira' => 0,
                'bingao' => 0,
            ],
            'payment_statuses' => [
                'matched' => 0,
                'overpaid' => 0,
                'divergent' => 0,
                'missing_payment' => 0,
                'no_items' => 0,
            ],
            'payment_status_amounts' => [
                'matched' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'overpaid' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'divergent' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'missing_payment' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'no_items' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
            ],
        ];

        foreach ($conversations as $conversation) {
            $sale = $saleSummaries[$conversation->id] ?? $this->saleItemExtractor->extractFromConversation($conversation);
            $attachments = $conversation->attachments;
            $receipts = $this->collectReceipts($attachments);
            $ocrCompletedCount = $attachments
                ->filter(fn ($attachment) => $attachment->ocrResult?->status === ConversationAttachmentOcrResult::STATUS_COMPLETED)
                ->count();

            if ($sale['items'] !== []) {
                $totals['conversations_with_items']++;
            }

            foreach ($sale['items'] as $key => $quantity) {
                $totals['items'][$key] = ($totals['items'][$key] ?? 0) + $quantity;
            }

            $conversationAmount = 0.0;
            $payerNames = [];
            $transactionIds = [];
            $receiptCount = count($receipts);

            foreach ($receipts as $receipt) {
                $conversationAmount += $receipt['amount'] ?? 0.0;
                $payerNames = [...$payerNames, ...$receipt['names']];

                if (($receipt['transaction_id'] ?? '') !== '') {
                    $transactionIds[] = $receipt['transaction_id'];
                }
            }

            $totals['attachments'] += $attachments->count();
            $totals['ocr_completed'] += $ocrCompletedCount;
            $totals['receipts'] += $receiptCount;
            $totals['amount'] += $conversationAmount;

            $expectedAmount = $this->expectedAmount($sale['items']);
            $difference = round($conversationAmount - $expectedAmount, 2);

            $row = [
                'conversation' => $conversation,
                'sale' => $sale,
                'attachments' => $attachments,
                'ocr_completed_count' => $ocrCompletedCount,
                'receipt_count' => $receiptCount,
                'amount' => $conversationAmount,
                'expected_amount' => $expectedAmount,
                'difference' => $difference,
                'payment_status' => $this->paymentStatus($sale['items'], $conversationAmount, $expectedAmount, $receiptCount),
                'payer_names' => array_values(array_unique($payerNames)),
                'transaction_ids' => array_values(array_unique($transactionIds)),
            ];

            $rows[] = $row;
            $status = (string) $row['payment_status'];
            $totals['payment_statuses'][$status] = ($totals['payment_statuses'][$status] ?? 0) + 1;
            $totals['payment_status_amounts'][$status] ??= ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0];
            $totals['payment_status_amounts'][$status]['count']++;
            $totals['payment_status_amounts'][$status]['expected_amount'] += (float) $row['expected_amount'];
            $totals['payment_status_amounts'][$status]['paid_amount'] += (float) $row['amount'];
            $totals['payment_status_amounts'][$status]['difference_amount'] += (float) $row['difference'];
            $rowsByStatus[$status] ??= [];
            $rowsByStatus[$status][] = $row;
        }

        $totals['items'] = array_filter($totals['items'], fn (int $quantity) => $quantity > 0);
        $totals['amount'] = round($totals['amount'], 2);

        foreach ($totals['payment_status_amounts'] as $status => $amounts) {
            $totals['payment_status_amounts'][$status] = [
                'count' => (int) $amounts['count'],
                'expected_amount' => round((float) $amounts['expected_amount'], 2),
                'paid_amount' => round((float) $amounts['paid_amount'], 2),
                'difference_amount' => round((float) $amounts['difference_amount'], 2),
            ];
        }

        return [
            'totals' => $totals,
            'rows' => $rows,
            'rows_by_status' => $rowsByStatus,
        ];
    }

    /**
     * @param array{
     *     totals: array<string, mixed>,
     *     rows: array<int, array<string, mixed>>,
     *     rows_by_status: array<string, array<int, array<string, mixed>>>
     * } $report
     * @return array{
     *     totals: array{
     *         conversations:int,
     *         conversations_with_items:int,
     *         attachments:int,
     *         ocr_completed:int,
     *         receipts:int,
     *         amount:float,
     *         items:array<string,int>,
     *         payment_statuses:array<string,int>,
     *         payment_status_amounts:array<string,array{count:int,expected_amount:float,paid_amount:float,difference_amount:float}>
     *     },
     *     rows: array<int, array<string, mixed>>,
     *     rows_by_status: array<string, array<int, array<string, mixed>>>
     * }
     */
    public function eligibleOnly(array $report): array
    {
        $rows = collect($report['rows'] ?? [])
            ->filter(fn (array $row) => $this->isEligibleRow($row))
            ->values();

        return $this->summarizeRows($rows);
    }

    /**
     * @param  Collection<int, ConversationAttachment>  $attachments
     * @return array<int, array{amount:?float,names:array<int,string>,transaction_id:string}>
     */
    private function collectReceipts(Collection $attachments): array
    {
        $grouped = [];

        foreach ($attachments as $attachment) {
            $ocrResult = $attachment->ocrResult;

            if (! $ocrResult) {
                continue;
            }

            $data = $ocrResult->extracted_data ?? [];

            if (($data['is_payment_receipt'] ?? false) !== true) {
                continue;
            }

            $transactionId = trim((string) ($data['transaction_id'] ?? ''));
            $amount = $this->parsePaymentAmount((string) $ocrResult->raw_text, $data['amount'] ?? null);
            $names = [];

            foreach (['payer_name', 'recipient_name'] as $nameKey) {
                $name = trim((string) ($data[$nameKey] ?? ''));

                if ($name !== '') {
                    $names[] = $name;
                }
            }

            $key = $this->receiptIdentityKey(
                transactionId: $transactionId,
                messageId: (int) $ocrResult->conversation_message_id,
                amount: $amount,
                names: $names
            );

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'amount' => $amount,
                    'names' => $names,
                    'transaction_id' => $transactionId,
                ];

                continue;
            }

            if ($grouped[$key]['amount'] === null && $amount !== null) {
                $grouped[$key]['amount'] = $amount;
            }

            $grouped[$key]['names'] = array_values(array_unique([
                ...$grouped[$key]['names'],
                ...$names,
            ]));

            if ($grouped[$key]['transaction_id'] === '' && $transactionId !== '') {
                $grouped[$key]['transaction_id'] = $transactionId;
            }
        }

        return array_values($grouped);
    }

    /**
     * @param  array<int,string>  $names
     */
    private function receiptIdentityKey(string $transactionId, int $messageId, ?float $amount, array $names): string
    {
        if ($transactionId !== '') {
            return 'tx:'.mb_strtolower($transactionId);
        }

        $normalizedNames = collect($names)
            ->map(fn (string $name) => mb_strtolower(trim($name)))
            ->filter()
            ->sort()
            ->implode('|');

        return 'msg:'.$messageId
            .'|amount:'.($amount !== null ? number_format($amount, 2, '.', '') : 'null')
            .'|names:'.$normalizedNames;
    }

    /**
     * @param  array<string, int>  $items
     */
    private function expectedAmount(array $items): float
    {
        $total = 0.0;

        foreach ($items as $key => $quantity) {
            $total += (self::ITEM_PRICES[$key] ?? 0.0) * $quantity;
        }

        return round($total, 2);
    }

    /**
     * @param  array<string, int>  $items
     */
    private function paymentStatus(array $items, float $paidAmount, float $expectedAmount, int $receiptCount): string
    {
        if ($items === []) {
            return 'no_items';
        }

        if ($receiptCount === 0 || $paidAmount <= 0) {
            return 'missing_payment';
        }

        if (abs($paidAmount - $expectedAmount) <= 0.01) {
            return 'matched';
        }

        return $paidAmount > $expectedAmount ? 'overpaid' : 'divergent';
    }

    /**
     * @param  Collection<int, array<string,mixed>>  $rows
     * @return array{
     *     totals: array{
     *         conversations:int,
     *         conversations_with_items:int,
     *         attachments:int,
     *         ocr_completed:int,
     *         receipts:int,
     *         amount:float,
     *         items:array<string,int>,
     *         payment_statuses:array<string,int>,
     *         payment_status_amounts:array<string,array{count:int,expected_amount:float,paid_amount:float,difference_amount:float}>
     *     },
     *     rows: array<int, array<string, mixed>>,
     *     rows_by_status: array<string, array<int, array<string, mixed>>>
     * }
     */
    private function summarizeRows(Collection $rows): array
    {
        $rowsByStatus = [
            'matched' => [],
            'overpaid' => [],
            'divergent' => [],
            'missing_payment' => [],
            'no_items' => [],
        ];

        $totals = [
            'conversations' => $rows->count(),
            'conversations_with_items' => 0,
            'attachments' => 0,
            'ocr_completed' => 0,
            'receipts' => 0,
            'amount' => 0.0,
            'items' => [
                'mesa' => 0,
                'cadeira' => 0,
                'bingao' => 0,
            ],
            'payment_statuses' => [
                'matched' => 0,
                'overpaid' => 0,
                'divergent' => 0,
                'missing_payment' => 0,
                'no_items' => 0,
            ],
            'payment_status_amounts' => [
                'matched' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'overpaid' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'divergent' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'missing_payment' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
                'no_items' => ['count' => 0, 'expected_amount' => 0.0, 'paid_amount' => 0.0, 'difference_amount' => 0.0],
            ],
        ];

        foreach ($rows as $row) {
            $items = is_array($row['sale']['items'] ?? null) ? $row['sale']['items'] : [];

            if ($items !== []) {
                $totals['conversations_with_items']++;
            }

            foreach ($items as $key => $quantity) {
                $totals['items'][$key] = ($totals['items'][$key] ?? 0) + (int) $quantity;
            }

            $totals['attachments'] += $row['attachments']->count();
            $totals['ocr_completed'] += (int) ($row['ocr_completed_count'] ?? 0);
            $totals['receipts'] += (int) ($row['receipt_count'] ?? 0);
            $totals['amount'] += (float) ($row['amount'] ?? 0.0);

            $status = (string) ($row['payment_status'] ?? 'no_items');
            $totals['payment_statuses'][$status] = ($totals['payment_statuses'][$status] ?? 0) + 1;
            $totals['payment_status_amounts'][$status]['count']++;
            $totals['payment_status_amounts'][$status]['expected_amount'] += (float) ($row['expected_amount'] ?? 0.0);
            $totals['payment_status_amounts'][$status]['paid_amount'] += (float) ($row['amount'] ?? 0.0);
            $totals['payment_status_amounts'][$status]['difference_amount'] += (float) ($row['difference'] ?? 0.0);

            $rowsByStatus[$status] ??= [];
            $rowsByStatus[$status][] = $row;
        }

        $totals['items'] = array_filter($totals['items'], fn (int $quantity) => $quantity > 0);
        $totals['amount'] = round($totals['amount'], 2);

        foreach ($totals['payment_status_amounts'] as $status => $amounts) {
            $totals['payment_status_amounts'][$status] = [
                'count' => (int) $amounts['count'],
                'expected_amount' => round((float) $amounts['expected_amount'], 2),
                'paid_amount' => round((float) $amounts['paid_amount'], 2),
                'difference_amount' => round((float) $amounts['difference_amount'], 2),
            ];
        }

        return [
            'totals' => $totals,
            'rows' => $rows->all(),
            'rows_by_status' => $rowsByStatus,
        ];
    }

    /**
     * @param  array<string,mixed>  $row
     */
    private function isEligibleRow(array $row): bool
    {
        $hasItems = ! empty($row['sale']['items'] ?? []);
        $hasReceipts = (int) ($row['receipt_count'] ?? 0) > 0;

        return $hasItems || $hasReceipts;
    }

    private function parsePaymentAmount(string $rawText, mixed $structuredAmount): ?float
    {
        $fromRawText = $this->parseAmountFromPaymentText($rawText);

        if ($fromRawText !== null) {
            return $fromRawText;
        }

        return $this->parseStructuredAmount($structuredAmount);
    }

    private function parseStructuredAmount(mixed $value): ?float
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return $this->parseStandaloneAmount($text);
    }

    private function parseAmountFromPaymentText(string $text): ?float
    {
        if (preg_match('/(?:r\$\s*)(\d{1,5}(?:\.\d{3})*(?:[,.]\d{2})?|\d{1,5})/iu', $text, $matches) === 1) {
            return $this->normalizeAmountNumber($matches[1]);
        }

        if (preg_match('/\bvalor\s*(?:de)?\s*(\d{1,5}(?:[,.]\d{2})?)/iu', $text, $matches) === 1) {
            return $this->normalizeAmountNumber($matches[1]);
        }

        return null;
    }

    private function parseStandaloneAmount(string $text): ?float
    {
        $trimmed = trim($text);

        if (preg_match('/^\d{1,5}\.\d{2}$/', $trimmed) === 1) {
            return $this->normalizeAmountNumber($trimmed);
        }

        if (preg_match('/^\d{1,5},\d{2}$/', $trimmed) === 1) {
            return $this->normalizeAmountNumber($trimmed);
        }

        return null;
    }

    private function normalizeAmountNumber(string $value): ?float
    {
        $normalized = trim($value);
        $normalized = str_contains($normalized, ',')
            ? str_replace('.', '', $normalized)
            : $normalized;
        $normalized = str_replace(',', '.', $normalized);

        return is_numeric($normalized) ? round((float) $normalized, 2) : null;
    }
}
