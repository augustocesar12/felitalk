<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
use App\Models\ConversationMessage;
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
    public function extractFromConversation(Conversation $conversation): array
    {
        $messages = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->whereNull('deleted_at')
            ->where('direction', 'inbound')
            ->whereIn('sender_type', ['contact', 'requester'])
            ->orderBy('id')
            ->get(['body']);

        return $this->extractFromMessages($messages);
    }

    /**
     * @param Collection<int, ConversationMessage> $messages
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>}
     */
    public function extractFromMessages(Collection $messages): array
    {
        $items = [
            'mesa' => 0,
            'cadeira' => 0,
            'bingao' => 0,
        ];
        $evidence = [];

        foreach ($messages as $message) {
            $body = trim((string) $message->body);

            if ($body === '') {
                continue;
            }

            $found = $this->extractFromText($body);

            if ($found === []) {
                continue;
            }

            foreach ($found as $key => $quantity) {
                $items[$key] += $quantity;
            }

            $evidence[] = Str::limit((string) preg_replace('/\s+/', ' ', $body), 180);
        }

        $items = array_filter($items, fn (int $quantity) => $quantity > 0);

        return [
            'items' => $items,
            'summary' => $this->summary($items),
            'evidence' => array_slice($evidence, -3),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function extractFromText(string $text): array
    {
        $normalized = $this->normalize($text);

        if ($this->looksLikeMenuOrPriceList($normalized)) {
            return [];
        }

        $items = [];

        foreach ($this->patterns() as $key => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $normalized, $matches, PREG_SET_ORDER) !== false) {
                    foreach ($matches as $match) {
                        $quantity = $this->quantityFromMatch($match, $key);

                        if ($quantity > 0) {
                            $items[$key] = ($items[$key] ?? 0) + $quantity;
                        }
                    }
                }
            }
        }

        return $items;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function patterns(): array
    {
        $intent = '(?:quero|queria|vou querer|gostaria|preciso|reservar|reserva|comprar|compra|pode separar|separa|pegar|vou pegar|ficar com|manda|inclui|adiciona|adicionar)?';
        $number = '(?<qty>\d{1,2}|uma|um|duas|dois|tres|quatro|cinco|seis|sete|oito|nove|dez)';

        return [
            'mesa' => [
                '/\b' . $intent . '\s*' . $number . '\s+(?:mesa|mesas)\b/u',
            ],
            'cadeira' => [
                '/\b' . $intent . '\s*' . $number . '\s+(?:cadeira|cadeiras|adicional|adicionais)\b/u',
            ],
            'bingao' => [
                '/\b' . $intent . '\s*' . $number . '\s+(?:bingao|bingo|cartela|cartelas)\b/u',
            ],
        ];
    }

    /**
     * @param array<string, string> $match
     */
    private function quantityFromMatch(array $match, string $itemKey): int
    {
        $value = $match['qty'] ?? '';

        if (is_numeric($value)) {
            $quantity = max(0, (int) $value);

            return $quantity <= (self::MAX_QUANTITY_BY_ITEM[$itemKey] ?? 20) ? $quantity : 0;
        }

        $quantity = match ($value) {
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

        return $quantity <= (self::MAX_QUANTITY_BY_ITEM[$itemKey] ?? 20) ? $quantity : 0;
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
     * @param array<string, int> $items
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
            $parts[] = $quantity . ' ' . $label;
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
}
