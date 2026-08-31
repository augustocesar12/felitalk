<?php

namespace App\Http\Controllers;

use App\Models\ConversationPayment;
use App\Services\Payments\AbacatePayService;
use App\Services\Payments\PaymentFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AbacatePayWebhookController extends Controller
{
    public function __construct(
        private readonly AbacatePayService $abacatePayService,
        private readonly PaymentFlowService $paymentFlowService,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        // AbacatePay v2 may identify the webhook as `type`; older examples use `event`.
        $event = (string) ($payload['event'] ?? $payload['type'] ?? '');

        if ($event === '') {
            Log::warning('AbacatePay webhook payload could not be decoded.', [
                'content_type' => $request->header('Content-Type'),
                'content_length' => strlen($request->getContent()),
                'input_keys' => array_keys($request->all()),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Evento nao informado.',
                'reason' => 'payload_format_unrecognized',
                'diagnostics' => [
                    'content_type' => $request->header('Content-Type'),
                    'content_encoding' => $request->header('Content-Encoding'),
                    'content_length' => strlen($request->getContent()),
                    'input_keys' => array_keys($request->all()),
                ],
            ], 422);
        }

        $payment = $this->resolvePayment($payload);

        if (! $payment) {
            Log::warning('AbacatePay webhook received for unknown payment.', [
                'event' => $event,
                'transparent_id' => $payload['data']['transparent']['id'] ?? null,
                'external_reference' => $payload['data']['transparent']['externalId']
                    ?? $payload['data']['transparent']['metadata']['externalReference']
                    ?? null,
            ]);

            return response()->json([
                'success' => true,
                'ignored' => true,
                'reason' => 'payment_not_found',
            ]);
        }

        $department = $payment->department;
        $settings = $this->abacatePayService->settings($department);
        $webhookSignature = (string) $request->header('X-Webhook-Signature', '');
        $abacateSignature = (string) $request->header('X-Abacate-Signature', '');
        $signature = $webhookSignature !== '' ? $webhookSignature : $abacateSignature;
        $signatureSource = match (true) {
            $webhookSignature !== '' => 'x-webhook-signature',
            $abacateSignature !== '' => 'x-abacate-signature',
            default => null,
        };
        $webhookSecret = (string) ($request->query('webhookSecret')
            ?? $request->route('webhookSecret')
            ?? '');

        if ($settings['webhook_secret'] === '' || ! hash_equals($settings['webhook_secret'], $webhookSecret)) {
            $reason = match (true) {
                $settings['webhook_secret'] === '' => 'webhook_secret_not_configured',
                $webhookSecret === '' => 'webhook_secret_not_received',
                default => 'webhook_secret_mismatch',
            };

            Log::warning('AbacatePay webhook secret validation failed.', [
                'reason' => $reason,
                'department_id' => $department->id,
                'configured_secret_fingerprint' => $settings['webhook_secret'] === ''
                    ? null
                    : substr(hash('sha256', $settings['webhook_secret']), 0, 12),
                'received_secret_fingerprint' => $webhookSecret === ''
                    ? null
                    : substr(hash('sha256', $webhookSecret), 0, 12),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Webhook secret invalido.',
                'reason' => $reason,
                'diagnostics' => [
                    'department_id' => $department->id,
                    'configured_secret_present' => $settings['webhook_secret'] !== '',
                    'received_secret_present' => $webhookSecret !== '',
                ],
            ], 401);
        }

        $isDevMode = filter_var($payload['devMode'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $unsignedDevReplay = $signature === ''
            && $isDevMode
            && $settings['environment'] === 'sandbox';

        if ($unsignedDevReplay) {
            Log::warning('Unsigned AbacatePay sandbox replay accepted after secret validation.', [
                'department_id' => $department->id,
                'event' => $event,
            ]);
        } elseif (! $this->abacatePayService->verifyWebhookSignature($request->getContent(), $signature)) {
            $normalizedSignature = preg_replace('/^sha256=/i', '', trim($signature)) ?? trim($signature);
            $reason = $signature === ''
                ? 'webhook_signature_not_received'
                : 'webhook_signature_mismatch';

            Log::warning('AbacatePay webhook signature validation failed.', [
                'reason' => $reason,
                'department_id' => $department->id,
                'signature_source' => $signatureSource,
                'signature_length' => strlen($normalizedSignature),
                'signature_fingerprint' => $normalizedSignature === ''
                    ? null
                    : substr(hash('sha256', $normalizedSignature), 0, 12),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Assinatura do webhook invalida.',
                'reason' => $reason,
                'diagnostics' => [
                    'signature_present' => $signature !== '',
                    'signature_source' => $signatureSource,
                    'signature_length' => strlen($normalizedSignature),
                    'payload_dev_mode' => $isDevMode,
                    'configured_environment' => $settings['environment'],
                    'unsigned_sandbox_replay_allowed' => $unsignedDevReplay,
                    'signature_format' => match (true) {
                        $normalizedSignature === '' => null,
                        ctype_xdigit($normalizedSignature) && strlen($normalizedSignature) === 64 => 'hex',
                        default => 'base64',
                    },
                ],
            ], 401);
        }

        match ($event) {
            'transparent.completed' => $this->paymentFlowService->markPaymentAsPaid($payment, $payload),
            'transparent.expired', 'billing.expired' => $this->paymentFlowService->markPaymentAsInactive($payment, 'expired', $payload),
            'transparent.canceled', 'billing.canceled' => $this->paymentFlowService->markPaymentAsInactive($payment, 'canceled', $payload),
            'transparent.refunded' => $payment->update([
                'status' => 'refunded',
                'provider_payload' => array_merge($payment->provider_payload ?? [], ['last_webhook' => $payload]),
            ]),
            'transparent.disputed' => $payment->update([
                'status' => 'failed',
                'provider_payload' => array_merge($payment->provider_payload ?? [], ['last_webhook' => $payload]),
            ]),
            default => null,
        };

        return response()->json([
            'success' => true,
            'payment_id' => $payment->id,
            'signature_validation' => $unsignedDevReplay ? 'skipped_for_sandbox_replay' : 'verified',
        ]);
    }

    private function resolvePayment(array $payload): ?ConversationPayment
    {
        $transparent = $payload['data']['transparent'] ?? [];
        $providerPaymentId = $transparent['id'] ?? null;
        $externalReference = $transparent['externalId']
            ?? $transparent['metadata']['externalReference']
            ?? null;

        if (! filled($providerPaymentId) && ! filled($externalReference)) {
            return null;
        }

        return ConversationPayment::query()
            ->where(function ($query) use ($providerPaymentId, $externalReference) {
                if (filled($providerPaymentId)) {
                    $query->where('provider_payment_id', $providerPaymentId);
                }

                if (filled($externalReference)) {
                    $query->orWhere('external_reference', $externalReference);
                }
            })
            ->with('department')
            ->latest('id')
            ->first();
    }

    private function payload(Request $request): array
    {
        $payload = $request->json()->all();

        if ($payload !== []) {
            return $payload;
        }

        $requestData = $request->all();

        if (filled($requestData['event'] ?? $requestData['type'] ?? null)) {
            return $requestData;
        }

        $candidates = [$request->getContent()];

        foreach (['payload', 'body', 'data'] as $key) {
            if (is_string($requestData[$key] ?? null)) {
                $candidates[] = $requestData[$key];
            }
        }

        foreach (array_keys($requestData) as $key) {
            if (is_string($key) && str_starts_with(ltrim($key), '{')) {
                $candidates[] = $key;
            }
        }

        foreach ($candidates as $candidate) {
            $decoded = $this->decodeJsonCandidate($candidate);

            if (is_array($decoded) && filled($decoded['event'] ?? $decoded['type'] ?? null)) {
                return $decoded;
            }
        }

        return $requestData;
    }

    private function decodeJsonCandidate(mixed $candidate): ?array
    {
        if (! is_string($candidate) || trim($candidate) === '') {
            return null;
        }

        $candidate = preg_replace('/^\xEF\xBB\xBF/', '', trim($candidate)) ?? trim($candidate);
        $candidate = html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (str_starts_with($candidate, '```')) {
            $candidate = preg_replace('/^```(?:json|js)?\s*/i', '', $candidate) ?? $candidate;
            $candidate = preg_replace('/\s*```$/', '', $candidate) ?? $candidate;
        }

        $decoded = json_decode($candidate, true);

        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            $urlDecoded = urldecode($candidate);
            $decoded = json_decode($urlDecoded, true);
        }

        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            $normalizedEscapes = preg_replace('/\\\\([^"\\\\\/bfnrtu])/', '$1', $candidate) ?? $candidate;
            $decoded = json_decode($normalizedEscapes, true);
        }

        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : null;
    }
}
