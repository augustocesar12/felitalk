<?php

namespace App\Http\Controllers;

use App\Models\PlatformAuditLog;
use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use App\Services\WhatsApp\MetaEmbeddedSignupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class MetaWhatsAppOnboardingController extends Controller
{
    public function configuration(Request $request, MetaEmbeddedSignupService $meta, OnboardingManager $onboarding): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        try {
            $configuration = $meta->publicConfiguration();
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        $nonce = Str::random(64);
        try {
            $onboarding->beginMetaAuthorization($request->user()->organization, $request->user(), $nonce);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403);
        }

        return response()->json($configuration + ['onboarding_token' => $nonce])
            ->header('Cache-Control', 'private, no-store');
    }

    public function diagnostic(Request $request, MetaEmbeddedSignupService $meta): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        $data = $request->validate([
            'attempt_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'stage' => ['required', Rule::in([
                'signup_started',
                'oauth_callback',
                'embedded_signup_event',
                'counterpart_timeout',
                'client_error',
            ])],
            'oauth_status' => ['nullable', Rule::in(['connected', 'not_authorized', 'unknown', 'other'])],
            'has_auth_response' => ['nullable', 'boolean'],
            'has_code' => ['nullable', 'boolean'],
            'embedded_event' => ['nullable', Rule::in([
                'FINISH',
                'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                'CANCEL',
                'ERROR',
            ])],
            'has_waba_id' => ['nullable', 'boolean'],
            'has_phone_number_id' => ['nullable', 'boolean'],
            'connection_mode' => ['nullable', Rule::in(['cloud_api', 'coexistence'])],
            'missing' => ['nullable', Rule::in(['authorization_code', 'waba_data', 'phone_number'])],
        ]);

        $configuration = $meta->publicConfiguration();
        $metadata = collect($data)->except(['attempt_id', 'stage'])->all();
        $metadata['attempt_id'] = $data['attempt_id'];
        $metadata['stage'] = $data['stage'];
        $metadata['configuration_id_suffix'] = substr((string) $configuration['configuration_id'], -6);
        $metadata['graph_version'] = $configuration['graph_version'];

        PlatformAuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'organization_id' => $request->user()->organization_id,
            'action' => 'whatsapp.meta.signup_diagnostic',
            'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(),
            'metadata' => $metadata,
        ]);

        return response()->json(status: 204);
    }

    public function connect(Request $request, MetaEmbeddedSignupService $meta, OnboardingManager $onboarding): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);
        // Existing Cloud API clients sent no mode before Coexistence was introduced.
        if (! $request->exists('connection_mode')) {
            $request->merge(['connection_mode' => 'cloud_api']);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:5000'],
            'waba_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:40'],
            'connection_mode' => ['required', Rule::in(['cloud_api', 'coexistence'])],
            'phone_number_id' => ['required_if:connection_mode,cloud_api', 'nullable', 'string', 'regex:/^[0-9]+$/', 'max:40'],
            'onboarding_token' => ['required', 'string', 'size:64'],
            'return_to' => ['nullable', 'in:onboarding'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        try {
            $onboarding->assertProviderAllowed($request->user()->organization, 'whatsapp_meta');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403);
        }

        // A saved connected state does not prove that the old token still has access.
        // Every new consent must consume its grant and validate the freshly issued token.
        $fingerprint = hash('sha256', json_encode([
            $request->user()->id, $data['code'], $data['waba_id'], $data['phone_number_id'] ?? null, $data['connection_mode'],
        ], JSON_THROW_ON_ERROR));
        $completed = $onboarding->completedMetaAuthorization($request->user()->organization, $data['onboarding_token'], $fingerprint);
        if ($completed) {
            return response()->json(['message' => 'WhatsApp conectado diretamente à Meta com sucesso.',
                'instance_id' => $completed->id, 'redirect_url' => $this->redirectUrl($data)]);
        }
        if (! $onboarding->consumeMetaAuthorization($request->user()->organization, $data['onboarding_token'])) {
            return response()->json(['message' => 'Esta autorização expirou. Inicie novamente a conexão com a Meta.'], 419);
        }

        try {
            $instance = $meta->connect($request->user()->organization, $data);
            $onboarding->channelEvent($request->user()->organization, $request->user(), 'onboarding.channel_connected', 'whatsapp_meta', ['instance_id' => $instance->id, 'status' => 'connected']);
            PlatformAuditLog::query()->create([
                'actor_id' => $request->user()->id,
                'organization_id' => $request->user()->organization_id,
                'action' => 'whatsapp.meta.connected',
                'route' => $request->route()?->getName(),
                'ip_address' => $request->ip(),
                'metadata' => ['whatsapp_instance_id' => $instance->id, 'phone_number_id_suffix' => substr((string) $instance->cloudApiPhoneNumberId(), -4)],
            ]);

            $onboarding->completeMetaAuthorization($request->user()->organization, $data['onboarding_token'], $fingerprint, $instance);

            return response()->json([
                'message' => 'WhatsApp conectado diretamente à Meta com sucesso.',
                'instance_id' => $instance->id,
                'redirect_url' => $this->redirectUrl($data),
            ]);
        } catch (RuntimeException $exception) {
            $onboarding->channelEvent($request->user()->organization, $request->user(), 'onboarding.channel_failed', 'whatsapp_meta', ['error_code' => class_basename($exception)]);
            Log::warning('Meta Embedded Signup connection failed.', [
                'organization_id' => $request->user()->organization_id,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            $onboarding->channelEvent($request->user()->organization, $request->user(), 'onboarding.channel_failed', 'whatsapp_meta', ['error_code' => class_basename($exception)]);
            Log::warning('Meta Embedded Signup connection failed.', [
                'organization_id' => $request->user()->organization_id,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Não foi possível concluir a conexão com a Meta. Revise a autorização e tente novamente.'], 422);
        }
    }

    private function redirectUrl(array $data): string
    {
        return ($data['return_to'] ?? null) === 'onboarding'
            ? route('onboarding.show')
            : route('settings.whatsapp-instances.index');
    }

    public function disconnect(Request $request, WhatsappInstance $instance, MetaEmbeddedSignupService $meta): RedirectResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);
        abort_unless($instance->organization_id === $request->user()->organization_id && $instance->isCloudApiProvider(), 404);
        $request->validate(['confirmation' => ['required', 'in:disconnect']]);

        $meta->disconnect($instance);
        PlatformAuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'organization_id' => $request->user()->organization_id,
            'action' => 'whatsapp.meta.disconnected',
            'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(),
            'metadata' => ['whatsapp_instance_id' => $instance->id],
        ]);

        return back()->with('success', 'Conexão local removida e credencial apagada. Para revogar a autorização na Meta, remova também o aplicativo nas Integrações Comerciais da Meta.');
    }
}
