<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class GuidedMessageInterpreter
{
    public function isGreeting(string $message): bool
    {
        return (bool) preg_match('/^(?:(?:oi|ola|bom dia|boa tarde|boa noite)[!,?. ]*)?(?:tudo bem[!?,. ]*)?$/u', $this->normalize($message))
            && trim($message) !== '';
    }

    public function isSchedulingRequest(string $message): bool
    {
        $text = $this->normalize($message);

        return (bool) preg_match(
            '/\b(?:agendar|agendamento|marcar|reservar|reserva|horario|horarios|disponibilidade|vaga|vagas|cortar (?:o )?cabelo|corte (?:de )?cabelo|fazer (?:a )?barba|cabelo e (?:a )?barba)\b/u',
            $text,
        );
    }

    public function date(string $message, CarbonImmutable $receivedAt): ?string
    {
        $text = $this->normalize($message);
        $today = $receivedAt->startOfDay();
        $date = null;

        if (preg_match('/\bdepois de amanha\b/u', $text)) {
            $date = $today->addDays(2);
        } elseif (preg_match('/\bamanha\b/u', $text)) {
            $date = $today->addDay();
        } elseif (preg_match('/\bhoje\b/u', $text)) {
            $date = $today;
        } elseif (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})(?:[\/.-](\d{4}))?\b/u', $text, $matches)) {
            $day = (int) $matches[1];
            $month = (int) $matches[2];
            $year = isset($matches[3]) ? (int) $matches[3] : $today->year;
            if (! isset($matches[3]) && ($month < $today->month || ($month === $today->month && $day < $today->day))) {
                $year++;
            }
            if (checkdate($month, $day, $year)) {
                $date = CarbonImmutable::create($year, $month, $day, 0, 0, 0, $receivedAt->timezone);
            }
        } elseif (preg_match('/\bdia\s+(\d{1,2})\b/u', $text, $matches)) {
            $day = (int) $matches[1];
            for ($offset = 0; $offset <= 3; $offset++) {
                $month = $today->startOfMonth()->addMonths($offset);
                if (checkdate($month->month, $day, $month->year)) {
                    $candidate = $month->day($day);
                    if ($candidate->gte($today)) {
                        $date = $candidate;
                        break;
                    }
                }
            }
        }

        return $date && $date->gte($today) && $date->lte($today->addMonths(3))
            ? $date->format('Y-m-d') : null;
    }

    public function period(string $message): ?string
    {
        $text = $this->normalize($message);

        return match (true) {
            (bool) preg_match('/\b(manha|cedo)\b/u', $text) => 'morning',
            (bool) preg_match('/\btarde\b/u', $text) => 'afternoon',
            (bool) preg_match('/\bnoite\b/u', $text) => 'evening',
            default => null,
        };
    }

    /** Return a catalog service only when the customer's words identify one clearly. */
    public function service(string $message, array $services): ?array
    {
        $text = $this->normalize($message);
        // "Quero cortar o cabelo" is a common way to request a service named "Corte".
        $text = preg_replace('/\bcortar\b/u', 'corte', $text);
        $matches = [];

        foreach ($services as $service) {
            $name = $this->normalize((string) ($service['name'] ?? ''));
            $words = array_values(array_filter(
                preg_split('/[^a-z0-9]+/u', $name) ?: [],
                fn (string $word) => ! in_array($word, ['de', 'do', 'da', 'dos', 'das', 'e', 'com'], true),
            ));
            if ($words === [] || count(array_unique($words)) !== count($words)) {
                continue;
            }
            if (collect($words)->every(fn (string $word) => (bool) preg_match('/\b'.preg_quote($word, '/').'\b/u', $text))) {
                $matches[] = ['service' => $service, 'specificity' => count($words)];
            }
        }

        if ($matches === []) {
            return null;
        }
        $specificity = max(array_column($matches, 'specificity'));
        $best = array_values(array_filter($matches, fn (array $match) => $match['specificity'] === $specificity));

        return count($best) === 1 ? $best[0]['service'] : null;
    }

    public function slotsForPeriod(array $slots, ?string $period): array
    {
        if ($period === null) {
            return $slots;
        }

        return array_values(array_filter($slots, function (array $slot) use ($period): bool {
            $hour = (int) substr((string) ($slot['time'] ?? ''), 0, 2);

            return match ($period) {
                'morning' => $hour < 12,
                'afternoon' => $hour >= 12 && $hour < 18,
                'evening' => $hour >= 18,
                default => true,
            };
        }));
    }

    public function slotsForPreference(
        array $slots,
        ?string $period,
        ?string $time,
        ?string $relation,
    ): array {
        $slots = $this->slotsForPeriod($slots, $period);
        if ($time === null || ! in_array($relation, ['before', 'after', 'exact'], true)) {
            return $slots;
        }

        return array_values(array_filter($slots, function (array $slot) use ($time, $relation): bool {
            $candidate = substr((string) ($slot['time'] ?? ''), 0, 5);
            if (! preg_match('/^\d{2}:\d{2}$/', $candidate)) {
                return false;
            }

            return match ($relation) {
                'before' => $candidate <= $time,
                'after' => $candidate >= $time,
                'exact' => $candidate === $time,
            };
        }));
    }

    private function normalize(string $message): string
    {
        return preg_replace('/\s+/', ' ', Str::ascii(Str::lower(trim($message))));
    }
}
