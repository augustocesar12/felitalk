<?php

namespace App\Services\Provisioning;

use Illuminate\Http\Request;
use RuntimeException;

final class ErproProvisioningSignature
{
    public function verify(Request $request): void
    {
        $eventId = (string) $request->header('X-ERPRO-Event-Id');
        $timestamp = (string) $request->header('X-ERPRO-Timestamp');
        $signature = (string) $request->header('X-ERPRO-Signature');
        if (! preg_match('/^[0-9a-f-]{36}$/i', $eventId) || ! ctype_digit($timestamp)
            || abs(now()->timestamp - (int) $timestamp) > (int) config('event_engine.provisioning_replay_seconds', 300)) {
            throw new RuntimeException('INVALID_TIMESTAMP');
        }
        $publicKey = trim((string) config('event_engine.erpro_provisioning_public_key'));
        if ($publicKey === '' && filled(config('event_engine.erpro_provisioning_public_key_path'))) {
            $publicKey = (string) @file_get_contents((string) config('event_engine.erpro_provisioning_public_key_path'));
        }
        $decoded = base64_decode($signature, true);
        $valid = $publicKey !== '' && $decoded !== false
            && openssl_verify($timestamp.'.'.$eventId.'.'.$request->getContent(), $decoded, $publicKey, OPENSSL_ALGO_SHA256) === 1;
        if (! $valid) throw new RuntimeException('INVALID_SIGNATURE');
    }
}
