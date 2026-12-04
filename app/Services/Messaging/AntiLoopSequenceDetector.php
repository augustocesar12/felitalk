<?php

namespace App\Services\Messaging;

use InvalidArgumentException;

/**
 * Pure diagnostic heuristic, not a dispatch policy.
 *
 * The caller must supply distinct, tenant/instance/conversation-scoped events
 * in chronological order. Only confirmed conversational automation replies
 * may be classified as automatic_reply. All other outbound events reset the
 * sequence. An inbound event does not prove that the remote sender is a bot.
 */
final class AntiLoopSequenceDetector
{
    /**
     * Detect a candidate automatic reply following repeated inbound/reply pairs.
     *
     * @param  list<array{kind: 'inbound'|'automatic_reply'|'reset', occurred_at: int}>  $events
     */
    public function wouldFlag(
        array $events,
        int $candidateAt,
        int $windowSeconds = 60,
        int $minimumCompletedPairs = 3,
    ): bool {
        if ($candidateAt < 0 || $windowSeconds < 1 || $minimumCompletedPairs < 1) {
            throw new InvalidArgumentException('Invalid anti-loop diagnostic parameters.');
        }

        $cutoff = $candidateAt - $windowSeconds;
        $previousAt = null;
        $pairs = 0;
        $awaitingReply = false;

        foreach ($events as $event) {
            $at = $event['occurred_at'];
            $kind = $event['kind'];

            if ($at < 0 || $at > $candidateAt || ($previousAt !== null && $at < $previousAt)) {
                throw new InvalidArgumentException('Anti-loop events must be chronological and not in the future.');
            }
            $previousAt = $at;

            if (! in_array($kind, ['inbound', 'automatic_reply', 'reset'], true)) {
                throw new InvalidArgumentException('Unknown anti-loop event kind.');
            }
            if ($at < $cutoff) {
                continue;
            }

            if ($kind === 'inbound') {
                // Multiple inbound messages without an intervening reply break
                // the strict alternating pattern; avoid counting a message burst.
                if ($awaitingReply) {
                    $pairs = 0;
                }
                $awaitingReply = true;

                continue;
            }

            if ($kind === 'automatic_reply' && $awaitingReply) {
                $pairs++;
                $awaitingReply = false;

                continue;
            }

            $pairs = 0;
            $awaitingReply = false;
        }

        return $awaitingReply && $pairs >= $minimumCompletedPairs;
    }
}
