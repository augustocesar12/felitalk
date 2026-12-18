<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;
use RuntimeException;

final class AssistantHistoryParser
{
    /** WhatsApp's pt-BR export (Android and iOS), with optional seconds. */
    public function parse(string $text, string $timezone): array
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException('history_encoding');
        }
        $text = str_replace(["\r\n", "\r", "\u{FEFF}", "\u{200E}", "\u{200F}"], ["\n", "\n", '', '', ''], $text);
        $monthFirst = $this->monthFirst($text);
        $rows = [];
        $current = null;
        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            // WhatsApp exports may use a bracketed 12-hour clock (AM/PM).
            if (preg_match('/^\s*\[?(\d{1,2})\/(\d{1,2})\/(\d{2}|\d{4}),?\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*([ap]\.?m\.?))?\]?(?:\s+-)?\s+(.*)$/iuD', $line, $match)) {
                if ($current !== null) {
                    $rows[] = $current;
                }
                $year = (int) $match[3];
                $year += $year < 100 ? 2000 : 0;
                $day = (int) $match[$monthFirst ? 2 : 1];
                $month = (int) $match[$monthFirst ? 1 : 2];
                $hour = (int) $match[4];
                $period = strtolower(str_replace('.', '', $match[7] ?? ''));
                if ($period !== '') {
                    if ($hour < 1 || $hour > 12) {
                        throw new RuntimeException('history_date');
                    }
                    $hour = ($hour % 12) + ($period === 'pm' ? 12 : 0);
                }
                if (! checkdate($month, $day, $year) || $hour > 23 || (int) $match[5] > 59 || (int) ($match[6] ?: 0) > 59) {
                    throw new RuntimeException('history_date');
                }
                $date = CarbonImmutable::create($year, $month, $day, $hour, (int) $match[5], (int) ($match[6] ?: 0), $timezone);
                $parts = explode(': ', $match[8], 2);
                $current = ['at' => $date, 'sender' => count($parts) === 2 ? $parts[0] : null,
                    'body' => count($parts) === 2 ? $parts[1] : $parts[0]];
            } elseif ($current !== null) {
                $current['body'] .= "\n".$line;
            } elseif (trim($line) !== '') {
                // Accept the standard WhatsApp encryption banner before the first timestamp.
                if (preg_match('/^(?:as mensagens e as ligações|as mensagens e chamadas|as mensagens e as chamadas|messages and calls|messages and calls are)\b/iu', trim($line))
                    && preg_match('/criptografia|criptografadas|encryption|encrypted/iu', $line)) {
                    continue;
                }
                throw new RuntimeException('history_format');
            }
        }
        if ($current !== null) {
            $rows[] = $current;
        }
        if ($rows === [] || count($rows) > 10000) {
            throw new RuntimeException('history_message_count');
        }

        $occurrences = [];
        foreach ($rows as &$row) {
            if (mb_strlen($row['body']) > 12000 || mb_strlen((string) $row['sender']) > 250) {
                throw new RuntimeException('history_message_length');
            }
            $row['attachment'] = null;
            if (preg_match('/(?:<(?:anexado|attached):\s*([^<>\n]+)>|^([^\n]+?)\s+\((?:arquivo anexado|file attached)\))/imu', $row['body'], $match)) {
                $row['attachment'] = trim($match[1] ?: $match[2]);
            }
            $row['missing_media'] = preg_match('/<(?:m[ií]dia oculta|media omitted)>|(?:imagem|[aá]udio|v[ií]deo|documento|figurinha) ocult[oa]/iu', $row['body']) === 1;
            $signature = hash('sha256', json_encode([$row['at']->format('c'), $row['sender'], $row['body']], JSON_THROW_ON_ERROR));
            $ordinal = $occurrences[$signature] = ($occurrences[$signature] ?? 0) + 1;
            $row['key'] = hash('sha256', $signature.'|'.$ordinal);
        }
        unset($row);

        return $rows;
    }

    private function monthFirst(string $text): bool
    {
        $monthFirst = false;
        $dayFirst = false;
        foreach (explode("\n", $text) as $line) {
            if (! preg_match('/^\s*\[?(\d{1,2})\/(\d{1,2})\/(\d{2}|\d{4}),?\s+\d{1,2}:\d{2}/u', $line, $match)) {
                continue;
            }
            $year = (int) $match[3];
            $year += $year < 100 ? 2000 : 0;
            $dmy = checkdate((int) $match[2], (int) $match[1], $year);
            $mdy = checkdate((int) $match[1], (int) $match[2], $year);
            if (! $dmy && ! $mdy) {
                throw new RuntimeException('history_date');
            }
            $monthFirst = $monthFirst || ($mdy && ! $dmy);
            $dayFirst = $dayFirst || ($dmy && ! $mdy);
            if ($monthFirst && $dayFirst) {
                throw new RuntimeException('history_date_order');
            }
        }

        // Preserve the existing day-first convention when every date is ambiguous.
        return $monthFirst;
    }
}
