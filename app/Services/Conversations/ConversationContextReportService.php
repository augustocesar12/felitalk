<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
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
    ) {
    }

    /**
     * @param Collection<int, Conversation> $conversations
     * @return array{
     *     totals: array{conversations:int,attachments:int,receipts:int,amount:float,items:array<string,int>},
     *     rows: array<int, array<string, mixed>>
     * }
     */
    public function build(Collection $conversations): array
    {
        $rows = [];
        $totals = [
            'conversations' => $conversations->count(),
            'attachments' => 0,
            'receipts' => 0,
            'amount' => 0.0,
            'items' => [
                'mesa' => 0,
                'cadeira' => 0,
                'bingao' => 0,
            ],
        ];

        foreach ($conversations as $conversation) {
            $sale = $this->saleItemExtractor->extractFromConversation($conversation);
            $attachments = $conversation->attachments;
            $ocrResults = $attachments
                ->map(fn ($attachment) => $attachment->ocrResult)
                ->filter();

            foreach ($sale['items'] as $key => $quantity) {
                $totals['items'][$key] = ($totals['items'][$key] ?? 0) + $quantity;
            }

            $conversationAmount = 0.0;
            $receiptCount = 0;
            $payerNames = [];
            $transactionIds = [];

            foreach ($ocrResults as $ocrResult) {
                $data = $ocrResult->extracted_data ?? [];

                if (($data['is_payment_receipt'] ?? false) === true) {
                    $receiptCount++;
                }

                $amount = $this->parsePaymentAmount((string) $ocrResult->raw_text, $data['amount'] ?? null);

                if ($amount !== null) {
                    $conversationAmount += $amount;
                }

                foreach (['payer_name', 'recipient_name'] as $nameKey) {
                    $name = trim((string) ($data[$nameKey] ?? ''));

                    if ($name !== '') {
                        $payerNames[] = $name;
                    }
                }

                $transactionId = trim((string) ($data['transaction_id'] ?? ''));

                if ($transactionId !== '') {
                    $transactionIds[] = $transactionId;
                }
            }

            $totals['attachments'] += $attachments->count();
            $totals['receipts'] += $receiptCount;
            $totals['amount'] += $conversationAmount;

            $expectedAmount = $this->expectedAmount($sale['items']);
            $difference = round($conversationAmount - $expectedAmount, 2);

            $rows[] = [
                'conversation' => $conversation,
                'sale' => $sale,
                'attachments' => $attachments,
                'receipt_count' => $receiptCount,
                'amount' => $conversationAmount,
                'expected_amount' => $expectedAmount,
                'difference' => $difference,
                'payment_status' => $this->paymentStatus($sale['items'], $conversationAmount, $expectedAmount, $receiptCount),
                'payer_names' => array_values(array_unique($payerNames)),
                'transaction_ids' => array_values(array_unique($transactionIds)),
            ];
        }

        $totals['items'] = array_filter($totals['items'], fn (int $quantity) => $quantity > 0);
        $totals['amount'] = round($totals['amount'], 2);

        return [
            'totals' => $totals,
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, int> $items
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
     * @param array<string, int> $items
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

        return $paidAmount > $expectedAmount ? 'overpaid' : 'underpaid';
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
