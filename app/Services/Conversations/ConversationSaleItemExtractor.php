<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ConversationSaleItemExtractor
{
    private const MAX_QUANTITY_BY_ITEM = [
        'mesa' => 10,
        'cadeira' => 20,
        'bingao' => 50,
    ];

    /**
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>}
     */
    public function extractFromConversation(Conversation $conversation, bool $includeUnconfirmed = false): array
    {
        $messages = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->with([
                'attachments' => fn ($query) => $query->select([
                    'id',
                    'conversation_message_id',
                    'direction',
                    'media_type',
                ]),
                'attachments.ocrResult',
            ])
            ->get(['id', 'body', 'direction', 'sender_type']);

        return $this->extractFromTimeline($messages, $includeUnconfirmed);
    }

    /**
     * @param  Collection<int, ConversationMessage>  $messages
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>}
     */
    public function extractFromMessages(Collection $messages, bool $includeUnconfirmed = false): array
    {
        $normalizedMessages = $messages->map(function (ConversationMessage $message) {
            $message->setRelation('attachments', collect());

            return $message;
        });

        return $this->extractFromTimeline($normalizedMessages, $includeUnconfirmed);
    }

    /**
     * @param  Collection<int, ConversationMessage>  $messages
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>}
     */
    private function extractFromTimeline(Collection $messages, bool $includeUnconfirmed): array
    {
        if ($messages instanceof EloquentCollection) {
            $messages->loadMissing('attachments.ocrResult');
        }

        $items = [
            'mesa' => 0,
            'cadeira' => 0,
            'bingao' => 0,
        ];
        $evidence = [];
        $segmentItems = [];
        $segmentEvidence = [];
        $segmentHasReceipt = false;
        $segmentHasAttendantConfirmation = false;

        foreach ($messages as $message) {
            if ($this->isAttendantConfirmationMessage($message)) {
                $confirmedItems = $this->extractItemsFromAttendantConfirmation(
                    (string) $message->body,
                    $segmentItems
                );

                foreach ($confirmedItems as $key => $quantity) {
                    if ($quantity > 0) {
                        $segmentItems[$key] = $quantity;
                    }
                }

                if (trim((string) $message->body) !== '') {
                    $segmentEvidence[] = Str::limit((string) preg_replace('/\s+/', ' ', (string) $message->body), 180);
                }

                $segmentHasAttendantConfirmation = true;
                $this->flushSegmentIfConfirmed(
                    $segmentItems,
                    $segmentEvidence,
                    $segmentHasReceipt,
                    $segmentHasAttendantConfirmation,
                    $items,
                    $evidence
                );

                continue;
            }

            if (! $this->isCustomerInboundMessage($message)) {
                continue;
            }

            $body = trim((string) $message->body);

            if ($body === '' && $message->attachments->isEmpty()) {
                continue;
            }

            $found = $body !== ''
                ? $this->extractFromText($body)
                : [];

            if ($found !== []) {
                // A receipt confirms the current purchase, but keep the segment
                // open for a following attendant confirmation. Only start a new
                // purchase when the customer actually mentions new items.
                if ($segmentItems !== [] && $segmentHasReceipt) {
                    $this->flushSegmentIfConfirmed(
                        $segmentItems,
                        $segmentEvidence,
                        $segmentHasReceipt,
                        $segmentHasAttendantConfirmation,
                        $items,
                        $evidence
                    );
                }

                foreach ($found as $key => $payload) {
                    $quantity = (int) ($payload['quantity'] ?? 0);
                    $mode = (string) ($payload['mode'] ?? 'absolute');

                    if ($quantity <= 0) {
                        continue;
                    }

                    if ($mode === 'additive') {
                        $segmentItems[$key] = ($segmentItems[$key] ?? 0) + $quantity;
                    } else {
                        $segmentItems[$key] = $quantity;
                    }
                }

                $segmentEvidence[] = Str::limit((string) preg_replace('/\s+/', ' ', $body), 180);
            }

            if ($this->messageHasReceiptAttachment($message)) {
                $segmentHasReceipt = true;
            }

        }

        $this->flushSegmentIfConfirmed(
            $segmentItems,
            $segmentEvidence,
            $segmentHasReceipt,
            $segmentHasAttendantConfirmation,
            $items,
            $evidence
        );

        if ($includeUnconfirmed && $segmentItems !== []) {
            foreach ($segmentItems as $key => $quantity) {
                $items[$key] += $quantity;
            }

            foreach ($segmentEvidence as $line) {
                $evidence[] = $line;
            }
        }

        $items = array_filter($items, fn (int $quantity) => $quantity > 0);

        return [
            'items' => $items,
            'summary' => $this->summary($items),
            'evidence' => array_slice($evidence, -3),
        ];
    }

    /**
     * @return array<string, array{quantity:int,mode:string}>
     */
    private function extractFromText(string $text): array
    {
        $normalized = $this->normalize($text);

        if ($this->looksLikeMenuOrPriceList($normalized)) {
            return [];
        }

        [$items, $normalized] = $this->extractTableSeatConfigurations($normalized);

        // Numbers after the noun identify an assigned table ("mesa 65"), not
        // a requested quantity. Quantities are expressed before the item.
        $normalized = preg_replace('/\bmesa\s+(?:(?:numero|n)\s*)?\d{1,3}\b/u', ' ', $normalized) ?? $normalized;

        foreach ($this->patterns() as $key => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $normalized, $matches, PREG_SET_ORDER) !== false) {
                    foreach ($matches as $match) {
                        $quantity = $this->quantityFromMatch($match, $key);
                        $mode = $this->resolveMatchMode($match);

                        if ($quantity > 0 && (! isset($items[$key]) || $mode === 'additive')) {
                            $items[$key] = [
                                'quantity' => $quantity,
                                'mode' => $mode,
                            ];
                        }
                    }
                }
            }
        }

        return $items;
    }

    /**
     * @return array{0: array<string, array{quantity:int,mode:string}>, 1: string}
     */
    private function extractTableSeatConfigurations(string $normalized): array
    {
        $items = [];
        $remaining = $normalized;
        $number = '(?<qty>\d{1,2}|uma|um|duas|dois|tres|quatro|cinco|seis|sete|oito|nove|dez)?';
        $seats = '(?<seats>\d{1,2}|quatro|cinco|seis|sete|oito|nove|dez)';
        $pattern = '/\b'.$number.'\s*(?:mesa|mesas)\s+(?:de|com|para)\s+'.$seats.'\s+lugar(?:es)?\b/u';

        if (preg_match_all($pattern, $normalized, $matches, PREG_SET_ORDER) === false) {
            return [$items, $remaining];
        }

        foreach ($matches as $match) {
            $tableQuantity = $this->quantityFromOptionalMatch($match['qty'] ?? '') ?: 1;
            $seatQuantity = $this->quantityFromOptionalMatch($match['seats'] ?? '');

            if ($tableQuantity <= 0 || $tableQuantity > (self::MAX_QUANTITY_BY_ITEM['mesa'] ?? 10)) {
                continue;
            }

            if ($seatQuantity < 4 || $seatQuantity > 10) {
                continue;
            }

            $items['mesa'] = [
                'quantity' => $tableQuantity,
                'mode' => 'absolute',
            ];
            $extraChairs = max(0, $seatQuantity - 4) * $tableQuantity;

            if ($extraChairs > 0 && $extraChairs <= (self::MAX_QUANTITY_BY_ITEM['cadeira'] ?? 20)) {
                $items['cadeira'] = [
                    'quantity' => $extraChairs,
                    'mode' => 'additive',
                ];
            }

            $remaining = str_replace($match[0], ' ', $remaining);
        }

        $remaining = preg_replace('/\s+/', ' ', $remaining) ?? $remaining;

        return [$items, trim($remaining)];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function patterns(): array
    {
        $intent = '(?:(?<mode>mais|adicionar|adiciona|adicional|acrescentar|acrescenta|incluir|inclui|outra|outro|tambem|também)\s+)?(?:quero|queria|vou querer|gostaria|preciso|reservar|reserva|comprar|compra|pode separar|separa|pegar|vou pegar|ficar com|manda)?';
        $number = '(?<qty>\d{1,2}|uma|um|duas|dois|tres|quatro|cinco|seis|sete|oito|nove|dez)';

        return [
            'mesa' => [
                '/\b'.$intent.'\s*'.$number.'\s+(?:mesa|mesas)\b/u',
                '/\b'.$intent.'\s*(?:mesa|mesas)\b/u',
            ],
            'cadeira' => [
                '/\b'.$intent.'\s*'.$number.'\s+(?:cadeira|cadeiras|adicional|adicionais)\b/u',
                '/\b'.$intent.'\s*(?:cadeira|cadeiras|adicional|adicionais)\b/u',
            ],
            'bingao' => [
                '/\b'.$intent.'\s*'.$number.'\s+(?:bingao|bingo|cartela|cartelas)\b/u',
                '/\b'.$intent.'\s*(?:bingao|bingo|cartela|cartelas)\b/u',
            ],
        ];
    }

    /**
     * @param  array<string, string>  $match
     */
    private function quantityFromMatch(array $match, string $itemKey): int
    {
        $quantity = $this->quantityFromOptionalMatch($match['qty'] ?? '');

        if ($quantity > 0) {
            return $quantity <= (self::MAX_QUANTITY_BY_ITEM[$itemKey] ?? 20) ? $quantity : 0;
        }

        return 1;
    }

    private function quantityFromOptionalMatch(string $value): int
    {
        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        return match ($value) {
            'uma', 'um' => 1,
            'duas', 'dois' => 2,
            'tres' => 3,
            'quatro' => 4,
            'cinco' => 5,
            'seis' => 6,
            'sete' => 7,
            'oito' => 8,
            'nove' => 9,
            'dez' => 10,
            default => 0,
        };
    }

    private function looksLikeMenuOrPriceList(string $normalized): bool
    {
        $hasPrice = preg_match('/(?:rs|r\$)\s*\d|(?:\d+[,.]\d{2})/u', $normalized) === 1;
        $hasMenuWords = preg_match('/\b(?:informacoes|valor|valores|cardapio|praca de alimentacao|cartela cheia|cinquina|pix para|cnpj|comprovante|confirmacao de pagamento)\b/u', $normalized) === 1;

        if ($hasPrice && $hasMenuWords) {
            return true;
        }

        $itemWordCount = preg_match_all('/\b(?:mesa|mesas|cadeira|cadeiras|bingao|bingo|cartela|cartelas)\b/u', $normalized);

        return $hasPrice && $itemWordCount >= 2;
    }

    /**
     * @param  array<string, string>  $match
     */
    private function resolveMatchMode(array $match): string
    {
        $mode = Str::lower(trim((string) ($match['mode'] ?? '')));

        return in_array($mode, ['mais', 'adicionar', 'adiciona', 'adicional', 'acrescentar', 'acrescenta', 'incluir', 'inclui', 'outra', 'outro', 'tambem', 'também'], true)
            ? 'additive'
            : 'absolute';
    }

    private function isCustomerInboundMessage(ConversationMessage $message): bool
    {
        return $message->direction === 'inbound'
            && in_array($message->sender_type, ['contact', 'requester'], true);
    }

    private function messageHasReceiptAttachment(ConversationMessage $message): bool
    {
        if (! $this->isCustomerInboundMessage($message)) {
            return false;
        }

        return $message->attachments->contains(
            fn (ConversationAttachment $attachment) => $attachment->direction === 'inbound'
                && (
                    $attachment->ocrResult !== null
                    || in_array($attachment->media_type, ['image', 'document'], true)
                )
        );
    }

    /**
     * @param  array<string, int>  $segmentItems
     * @param  array<int, string>  $segmentEvidence
     * @param  array<string, int>  $items
     * @param  array<int, string>  $evidence
     */
    private function flushSegmentIfConfirmed(
        array &$segmentItems,
        array &$segmentEvidence,
        bool &$segmentHasReceipt,
        bool &$segmentHasAttendantConfirmation,
        array &$items,
        array &$evidence
    ): void {
        if ($segmentItems === []) {
            $segmentHasReceipt = false;
            $segmentHasAttendantConfirmation = false;

            return;
        }

        if (! $segmentHasReceipt && ! $segmentHasAttendantConfirmation) {
            return;
        }

        foreach ($segmentItems as $key => $quantity) {
            $items[$key] += $quantity;
        }

        foreach ($segmentEvidence as $line) {
            $evidence[] = $line;
        }

        $segmentItems = [];
        $segmentEvidence = [];
        $segmentHasReceipt = false;
        $segmentHasAttendantConfirmation = false;
    }

    /**
     * @param  array<string, int>  $items
     */
    private function summary(array $items): string
    {
        if ($items === []) {
            return '';
        }

        $labels = [
            'mesa' => ['Mesa', 'Mesas'],
            'cadeira' => ['Cadeira', 'Cadeiras'],
            'bingao' => ['Bingao', 'Bingoes/cartelas'],
        ];

        $parts = [];

        foreach ($items as $key => $quantity) {
            $label = $labels[$key][$quantity === 1 ? 0 : 1] ?? $key;
            $parts[] = $quantity.' '.$label;
        }

        return implode(', ', $parts);
    }

    private function normalize(string $text): string
    {
        return Str::of($text)
            ->ascii()
            ->lower()
            ->replaceMatches('/r\$\s*/', 'rs ')
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->toString();
    }

    /**
     * @param  array<string, int>  $currentSegmentItems
     * @return array<string, int>
     */
    private function extractItemsFromAttendantConfirmation(string $text, array $currentSegmentItems): array
    {
        $normalized = $this->normalize($text);

        if ($normalized === '') {
            return [];
        }

        $items = [];
        $confirmedTableCount = $this->extractConfirmedTableCount($normalized);

        if ($confirmedTableCount > 0) {
            $items['mesa'] = $confirmedTableCount;
        } elseif (($currentSegmentItems['mesa'] ?? 0) > 0) {
            $items['mesa'] = (int) $currentSegmentItems['mesa'];
        } elseif (preg_match('/\bsua mesa\b/u', $normalized) === 1) {
            $items['mesa'] = 1;
        }

        foreach (['cadeira', 'bingao'] as $itemKey) {
            if (($currentSegmentItems[$itemKey] ?? 0) > 0) {
                $items[$itemKey] = (int) $currentSegmentItems[$itemKey];
            }
        }

        return array_filter($items, fn (int $quantity) => $quantity > 0);
    }

    private function extractConfirmedTableCount(string $normalized): int
    {
        if (preg_match('/\bmesa\b/u', $normalized) !== 1 && preg_match('/\bmesas\b/u', $normalized) !== 1) {
            return 0;
        }

        preg_match_all('/\b\d{2,3}\b/u', $normalized, $matches);
        $numbers = collect($matches[0] ?? [])
            ->map(fn (string $value) => (int) $value)
            ->filter(fn (int $value) => $value >= 1 && $value <= 999)
            ->values();

        return $numbers->isNotEmpty()
            ? min($numbers->count(), self::MAX_QUANTITY_BY_ITEM['mesa'])
            : 0;
    }

    private function isAttendantConfirmationMessage(ConversationMessage $message): bool
    {
        if ($message->direction !== 'outbound') {
            return false;
        }

        $normalized = $this->normalize((string) $message->body);

        if ($normalized === '') {
            return false;
        }

        foreach ([
            '/\bpagamento confirmad[oa]\b/u',
            '/\bcompra confirmad[oa]\b/u',
            '/\breserva confirmad[oa]\b/u',
            '/\bmesa (?:numero|n(?:u|ú)mero)\b/u',
            '/\bsua mesa (?:e|eh)\b/u',
            '/\bobrigad[oa] pela aquisicao\b/u',
            '/\bretirar as pulseiras\b/u',
            '/\bpode por no nome\b/u',
        ] as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        foreach ([
            '/\bsuas mesas (?:sao|serao)\b/u',
            '/\bvao estar no seu nome\b/u',
            '/\bvai estar no seu nome\b/u',
        ] as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }
}
