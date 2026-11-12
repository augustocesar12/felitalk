<?php

namespace App\Services\Messaging;

use Throwable;

final class OutboundRetryPolicy
{
    /** @param array<string, mixed> $failure */
    public function classify(array $failure, ?Throwable $exception = null): OutboundFailureClass
    {
        $declared = (string) ($failure['failure_class'] ?? '');
        if (in_array($declared, ['retryable_safe', 'transient_retryable'], true)) {
            return OutboundFailureClass::Transient;
        }
        if (in_array($declared, ['permanent_failure', 'definitive_failure'], true)) {
            return OutboundFailureClass::Definitive;
        }
        if ($exception !== null || $declared === 'outcome_unknown') {
            return OutboundFailureClass::Uncertain;
        }

        $status = (int) ($failure['status'] ?? data_get($failure, 'body.status') ?? 0);
        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true)) {
            return OutboundFailureClass::Definitive;
        }

        return OutboundFailureClass::Uncertain;
    }

    public function maximumAttempts(): int
    {
        return max(0, (int) config('message_governor.retry.max_attempts', 2));
    }

    public function delayForAttempt(int $attempt): int
    {
        $delays = config('message_governor.retry.delays_seconds', [60, 300]);
        $delays = is_array($delays) ? array_values($delays) : [60, 300];

        return max(1, (int) ($delays[$attempt - 1] ?? end($delays) ?: 300));
    }
}
