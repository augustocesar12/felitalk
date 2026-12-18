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
        'presunto e queijo', 'presunto e mussarela',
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
        if ($body === '' || mb_strlen($body) > 12000) {
            return null;
        }
        $roster = $this->roster($body);
        if ($roster !== null) {
            return [['kind' => 'roster', 'subject' => 'Lista de compras informadas',
                'entries' => $roster['entries'], 'stated_total' => $roster['stated_total'],
                'description' => 'Lista para conciliação, sem lançamento de vendas.', 'evidence' => $body]];
        }
        $text = implode("\n", array_map(self::key(...), preg_split('/\R/u', $body)));
        $flavors = $this->flavors((int) $message->organization_id, (int) $message->assistant_workspace_id);
        $pattern = implode('|', array_map(fn ($s) => preg_quote($s, '~'), array_keys($flavors)));

        // Explicit half-and-half orders retain the quantity without inventing flavors.
        if (preg_match('~^([a-z][a-z .,-]{1,80}?)\s+(\d{1,2})\s+pizza(?:s)?\s+(?:feito\s+)?1/2\s*(?:a|e|/)\s*1/2[.! ]*$~u', $text, $half)
            && (int) $half[2] >= 1 && (int) $half[2] <= 50) {
            return [['kind' => 'order', 'subject' => trim($half[1]),
                'items' => [['flavor' => 'Meio a meio (sabores pendentes)', 'quantity' => (int) $half[2], 'unit_price_cents' => null]],
                'description' => 'Sabores do meio a meio não informados.', 'evidence' => $body]];
        }

        // A message can contain an instruction line and a single order on the next line.
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($line) => $line !== ''));
        $lines = array_values(array_filter($lines, fn ($line) => ! preg_match('/^(?:anota(?:r)? (?:na|em) (?:planilha|lista)(?: por favor)?|por favor)[.! ]*$/u', $line)));
        if (count($lines) > 2 || $lines === []) {
            return null;
        }
        if (count($lines) === 2 && preg_match('~^([a-z][a-z .,()-]{1,80})$~u', $lines[0])) {
            $text = $lines[0].' '.$lines[1];
        } elseif (count($lines) === 1) {
            $text = $lines[0];
        } else {
            return null;
        }
        $itemPattern = '(\d{1,2})\s+(?:(?:de|pizza(?:s)?\s+de)\s+)?('.$pattern.')';
        // Locate complete items, preferring the longest configured flavor.
        preg_match_all('~(?<![\pL\d/])'.$itemPattern.'(?![\pL\d/])~u', $text, $matches, PREG_OFFSET_CAPTURE);
        $subject = null;
        $items = [];
        $end = 0;
        foreach ($matches[0] as $index => [$match, $offset]) {
            $between = trim(substr($text, $end, $offset - $end));
            if ($index === 0) {
                $subject = trim((string) preg_replace('/\s+ped(?:iu|iram|e)$/u', '', $between), " \t:,-");
                if ($subject !== '' && ! preg_match('/^[a-z][a-z .,()\-]{1,100}$/u', $subject)) {
                    return null;
                }
            } elseif (! preg_match('/^(?:,|e|\+)?$/u', $between)) {
                return null;
            }
            $qty = (int) $matches[1][$index][0];
            if ($qty < 1 || $qty > 50 || count($items) >= 20) {
                return null;
            }
            $items[] = ['flavor' => $flavors[$matches[2][$index][0]], 'quantity' => $qty, 'unit_price_cents' => null];
            $end = $offset + strlen($match);
        }
        if ($items !== []) {
            $suffix = trim(substr($text, $end), " \t.!,-");
            if ($suffix !== '') {
                if ($subject || ! preg_match('/^[a-z][a-z .,()\-]{1,100}$/u', $suffix)) {
                    return null;
                }
                $subject = (string) preg_replace('/\s+minh[ao] (?:mae|pai|tio|tia|filho|filha)$/u', '', $suffix);
            }
        } else {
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

    private function roster(string $body): ?array
    {
        $entries = [];
        $stated = null;
        $header = false;
        foreach (preg_split('/\R/u', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $key = self::key($line);
            if (preg_match('/(?:quem ja comprou|lista (?:de |dos )?compr|compraram (?:as )?pizzas)/u', $key)) {
                $header = true;

                continue;
            }
            if (preg_match('/^(\d{1,4})\s+total[.! ]*$/u', $key, $m)) {
                $stated = (int) $m[1];

                continue;
            }
            if (! preg_match('/^(.{2,100}?)\s*[-–]\s*(\d{1,2})[.! ]*$/u', $line, $m)
                || (int) $m[2] < 1 || (int) $m[2] > 50
                || ! preg_match('/^[\pL][\pL .(),&\-]+$/u', trim($m[1]))) {
                return null;
            }
            $entries[] = ['subject' => trim($m[1]), 'quantity' => (int) $m[2]];
        }
        if ($entries === [] || count($entries) > 200 || (! $header && $stated === null && count($entries) < 2)) {
            return null;
        }

        return ['entries' => $entries, 'stated_total' => $stated];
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
