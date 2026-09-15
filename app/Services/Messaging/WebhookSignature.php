<?php

namespace App\Services\Messaging;

final class WebhookSignature
{
    public function sign(string $body, string $secret, string $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public function verify(string $body, string $secret, string $timestamp, string $signature, ?int $now = null): bool
    {
        if (! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > (int) config('event_engine.replay_window_seconds', 300)) {
            return false;
        }

        return hash_equals($this->sign($body, $secret, $timestamp), $signature);
    }
}
