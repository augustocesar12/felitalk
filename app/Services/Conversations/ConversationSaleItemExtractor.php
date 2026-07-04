<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ConversationSaleItemExtractor
{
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
        $items = [];

        foreach ($this->patterns() as $key => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $normalized, $matches, PREG_SET_ORDER) !== false) {
                    foreach ($matches as $match) {
                        $quantity = $this->quantityFromMatch($match);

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
        $number = '(?<qty>\d{1,3}|uma|um|duas|dois|tres|quatro|cinco|seis|sete|oito|nove|dez)';

        return [
            'mesa' => [
                '/\b' . $number . '\s+(?:mesa|mesas)\b/u',
                '/\b(?:mesa|mesas)\s*(?:x|:|-)?\s*' . $number . '\b/u',
            ],
            'cadeira' => [
                '/\b' . $number . '\s+(?:cadeira|cadeiras|adicional|adicionais)\b/u',
                '/\b(?:cadeira|cadeiras|adicional|adicionais)\s*(?:x|:|-)?\s*' . $number . '\b/u',
            ],
            'bingao' => [
                '/\b' . $number . '\s+(?:bingao|bingo|cartela|cartelas)\b/u',
                '/\b(?:bingao|bingo|cartela|cartelas)\s*(?:x|:|-)?\s*' . $number . '\b/u',
            ],
        ];
    }

    /**
     * @param array<string, string> $match
     */
    private function quantityFromMatch(array $match): int
    {
        $value = $match['qty'] ?? '';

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
