<?php

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AssistantPizzaOrders
{
    private const FLAVORS = [
        'calabresa', 'presunto', 'mussarela', 'muçarela', 'mozarela', 'portuguesa',
        'frango', 'frango com catupiry', 'marguerita', 'marguerita', 'pepperoni',
        'quatro queijos', '4 queijos', 'bacon', 'palmito', 'napolitana',
    ];

    public static function key(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($value))));
    }

    /** Return null when the text is outside the conservative order grammar. */
    public function extract(AssistantMessage $message): ?array
    {
        $body = trim((string) $message->body);
        if ($this->isInstruction(self::key($body))) {
            return [];
        }
        if ($body === '' || mb_strlen($body) > 500 || preg_match('/[\r\n]/', $body)) {
            return null;
        }
        $text = self::key($body);
        if ($this->isInstruction($text)) {
            return [];
        }
        $flavors = $this->flavors((int) $message->organization_id, (int) $message->assistant_workspace_id);
        $pattern = implode('|', array_map(fn ($s) => preg_quote($s, '~'), array_keys($flavors)));
        $item = '(\d{1,2})\s+(?:(?:de|pizza(?:s)?\s+de)\s+)?('.$pattern.')';
        $parts = preg_split('/\s*(?:,|\be\b|\+)\s*(?=\d)/u', $text);
        $subject = null;
        $items = [];
        foreach ($parts as $index => $part) {
            $prefix = $index === 0 ? '(?:(?<subject>[a-z][a-z .,]{1,80}?)(?:\s+ped(?:iu|iram|e)|\s*[:,-])?\s+)?' : '';
            if (! preg_match('~^'.$prefix.$item.'[.! ]*$~u', $part, $m)) {
                $items = [];
                break;
            }
            if ($index === 0) {
                $subject = trim($m['subject'] ?? '');
                $qty = (int) $m[2];
                $flavor = $m[3];
            } else {
                $qty = (int) $m[1];
                $flavor = $m[2];
            }
            if ($qty < 1 || $qty > 50) {
                return null;
            }
            $items[] = ['flavor' => $flavors[$flavor], 'quantity' => $qty, 'unit_price_cents' => null];
        }
        if ($items === []) {
            // A short, explicit addition can inherit the flavor from the same author's
            // immediately preceding order within 30 minutes.
            if (! preg_match('/^mais\s+(\d{1,2})(?:\s+unidades?)?[.! ]*$/', $text, $m) || (int) $m[1] < 1 || (int) $m[1] > 50) {
                return null;
            }
            $previous = $this->previousFromAuthor($message);
            if (! $previous || ! preg_match('~^(?:(?<subject>[a-z][a-z .,]{1,80}?)(?:\s+ped(?:iu|iram|e)|\s*[:,-])?\s+)?(\d{1,2})\s+(?:de\s+)?('.$pattern.')[.! ]*$~u', self::key((string) $previous->body), $prior)) {
                return null;
            }
            $subject = trim($prior['subject'] ?? '');
            $items = [['flavor' => $flavors[$prior[3]], 'quantity' => (int) $m[1], 'unit_price_cents' => null]];
        }
        if (! $subject || $subject === 'eu') {
            $subject = $message->historical_sender ?: ($message->sender_jid ?: null);
        }
        if (! $subject) {
            return null;
        }

        return [['kind' => 'order', 'subject' => $subject, 'items' => $items,
            'description' => 'Pedido identificado no texto', 'evidence' => $body]];
    }

    public function isInstruction(string $text): bool
    {
        // Ingredient weights, recipes and shopping lists are never sales.
        return (bool) preg_match('/\b(?:receita|ingredientes?|embalagens?|massa[s]?|gramas?|kg|grama)\b|\b\d+\s*g\b|\b(?:por|para|pra)\s+(?:cada\s+)?\d*\s*pizzas?\b/u', $text);
    }

    private function flavors(int $organization, int $workspace): array
    {
        $result = [];
        foreach (self::FLAVORS as $flavor) {
            $result[self::key($flavor)] = $flavor;
        }
        foreach (DB::table('assistant_catalog_items')->where('organization_id', $organization)
            ->where('assistant_workspace_id', $workspace)->where('is_active', true)->get() as $item) {
            $result[self::key($item->name)] = $item->name;
            foreach (json_decode($item->aliases ?: '[]', true) ?: [] as $alias) {
                if (is_string($alias) && self::key($alias) !== '') {
                    $result[self::key($alias)] = $item->name;
                }
            }
        }
        uksort($result, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $result;
    }

    private function previousFromAuthor(AssistantMessage $message): ?AssistantMessage
    {
        $historical = $message->assistant_history_import_id !== null;
        $date = $historical ? $message->historical_at : $message->created_at;
        if (! $date) {
            return null;
        }
        $column = $historical ? 'historical_at' : 'created_at';
        $query = AssistantMessage::query()->where('organization_id', $message->organization_id)
            ->where('assistant_workspace_id', $message->assistant_workspace_id)
            ->where('assistant_channel_id', $message->assistant_channel_id)
            ->where('chat_jid', $message->chat_jid)
            ->where($column, '>=', $date->copy()->subMinutes(30))
            ->where(function ($q) use ($column, $date, $message) {
                $q->where($column, '<', $date)->orWhere(fn ($q) => $q->where($column, $date)->where('id', '<', $message->id));
            });
        $historical ? $query->whereNotNull('assistant_history_import_id') : $query->whereNull('assistant_history_import_id');

        return $query->orderByDesc($column)->orderByDesc('id')->limit(20)->get()->first(function ($prior) use ($message, $historical) {
            return $historical ? $prior->historical_sender === $message->historical_sender
                : $prior->sender_jid === $message->sender_jid;
        });
    }

    public function price(int $organization, int $workspace, string $flavor, $date): ?int
    {
        if (! $date) {
            return null;
        }
        $value = DB::table('assistant_catalog_items')->where('organization_id', $organization)
            ->where('assistant_workspace_id', $workspace)->where('name_key', self::key($flavor))
            ->where('is_active', true)->whereNotNull('effective_from')
            ->where('effective_from', '<=', $date)->value('unit_price_cents');

        return $value === null ? null : (int) $value;
    }
}
