<?php

namespace App\Services\Scheduling;

final class GroupSlotPlanner
{
    /**
     * A bounded search across authoritative individual slot candidates.
     * Simultaneous mode requires one service per person. Consecutive follows the draft order.
     */
    public function combine(array $candidates, string $relationship): array
    {
        $results = [];
        $visited = 0;
        $limited = false;
        $search = function (int $index, array $chosen) use (&$search, &$results, &$visited, &$limited, $candidates, $relationship): void {
            if (count($results) >= 5 || ++$visited > 10000) {
                $limited = true;

                return;
            }
            if ($index === count($candidates)) {
                $results[] = $chosen;

                return;
            }
            foreach ($candidates[$index] as $candidate) {
                if (count($results) >= 5 || $visited > 10000) {
                    $limited = true;
                    break;
                }
                if (! $this->compatible($candidate, $chosen, $relationship)) {
                    continue;
                }
                $search($index + 1, [...$chosen, $candidate]);
            }
        };
        if (count($candidates) >= 2 && count($candidates) <= 12) {
            $search(0, []);
        }

        return ['plans' => $results, 'limited' => $limited];
    }

    private function compatible(array $candidate, array $chosen, string $relationship): bool
    {
        if ($chosen !== []) {
            if ($relationship === 'simultaneous' && $candidate['start'] !== $chosen[0]['start']) {
                return false;
            }
            if ($relationship === 'consecutive' && $candidate['start'] !== $chosen[array_key_last($chosen)]['end']) {
                return false;
            }
        }
        foreach ($chosen as $other) {
            if (($candidate['customer_id'] === $other['customer_id'] || $candidate['professional_id'] === $other['professional_id'])
                && $candidate['start'] < $other['end'] && $other['start'] < $candidate['end']) {
                return false;
            }
        }

        return true;
    }
}
