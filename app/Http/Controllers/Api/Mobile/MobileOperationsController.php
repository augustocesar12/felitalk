<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\OrganizationOnboarding;
use App\Models\PlatformAuditLog;
use App\Models\WhatsappInstance;
use App\Services\Mobile\MobileAccessPolicy;
use App\Services\Onboarding\OnboardingManager;
use App\Services\Onboarding\ProductReadiness;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\MetaEmbeddedSignupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class MobileOperationsController extends Controller
{
    public function home(Request $request, ConversationPermissionService $conversations, MobileAccessPolicy $access): JsonResponse
    {
        $user = $request->user();
        $visible = $conversations->applyVisibility(Conversation::query(), $user);
        $instances = WhatsappInstance::query()
            ->where('organization_id', $user->organization_id)
            ->where('is_active', true);

        return response()->json([
            'generated_at' => now()->toISOString(),
            'timezone' => $user->organization?->timezone ?: config('app.timezone'),
            'capabilities' => $access->capabilities($user),
            'whatsapp' => [
                'status' => $this->aggregateChannelState((clone $instances)->get()),
                'active_instances' => (clone $instances)->count(),
                'connected_instances' => (clone $instances)->where('status', 'connected')->count(),
            ],
            'automation' => [
                'enabled' => $user->organization->hasFeature('automation'),
                'paused_conversations' => (clone $visible)->where(function ($query): void {
                    $query->where('requires_human', true)->orWhereNotNull('assigned_user_id');
                })->where('status', '!=', 'closed')->count(),
            ],
            'conversations' => [
                'open' => (clone $visible)->where('status', '!=', 'closed')->count(),
                'unread' => (clone $visible)->where('status', '!=', 'closed')->where('unread_count', '>', 0)->count(),
                'waiting' => (clone $visible)->where('status', 'waiting')->whereNull('assigned_user_id')->count(),
            ],
            'sections' => [
                'scheduling' => ['available' => (bool) data_get($access->capabilities($user), 'scheduling.enabled')],
                'receipts' => ['available' => (bool) data_get($access->capabilities($user), 'payments')],
            ],
        ]);
    }

    public function onboarding(Request $request, OnboardingManager $onboarding): JsonResponse
    {
        $organization = $request->user()->organization;

        return response()->json($this->onboardingResponse($request, $onboarding, $onboarding->state($organization)));
    }

    public function startOnboarding(Request $request, OnboardingManager $onboarding): JsonResponse
    {
        try {
            $state = $onboarding->start($request->user()->organization, $request->user());

            return response()->json($this->onboardingResponse($request, $onboarding, $state));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403);
        }
    }

    public function completeOnboardingStep(Request $request, string $step, OnboardingManager $onboarding): JsonResponse
    {
        try {
            $state = $onboarding->completeStep($request->user()->organization, $request->user(), $step);

            return response()->json($this->onboardingResponse($request, $onboarding, $state));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function revisitOnboardingStep(Request $request, string $step, OnboardingManager $onboarding): JsonResponse
    {
        try {
            $state = $onboarding->revisit($request->user()->organization, $request->user(), $step);

            return response()->json($this->onboardingResponse($request, $onboarding, $state));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function channels(Request $request, OnboardingManager $onboarding): JsonResponse
    {
        $user = $request->user();
        $instances = WhatsappInstance::query()
            ->where('organization_id', $user->organization_id)
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $instances->map(fn (WhatsappInstance $instance): array => [
                'id' => $instance->id,
                'name' => $instance->name,
                'provider' => $instance->provider,
                'phone_number' => $instance->displayPhoneNumber(),
                'state' => $this->channelState($instance),
                'is_active' => $instance->is_active,
                'last_connected_at' => $instance->last_connected_at?->toISOString(),
                'pairing_expires_at' => $instance->pairing_expires_at?->toISOString(),
                'attention_code' => $instance->provisioning_error,
            ])->values(),
            'allowed_providers' => [
                'meta_cloud_api' => $onboarding->providerAllowed($user->organization, 'whatsapp_meta'),
                'evolution_go' => $onboarding->providerAllowed($user->organization, 'evolution'),
            ],
            'can_manage' => $user->canManageWhatsappInstances(),
        ]);
    }

    public function disconnectChannel(
        Request $request,
        WhatsappInstance $instance,
        MetaEmbeddedSignupService $meta,
        OnboardingManager $onboarding,
    ): JsonResponse {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);
        abort_unless($instance->organization_id === $request->user()->organization_id, 404);
        $request->validate(['confirmation' => ['required', 'in:disconnect']]);

        if (! $instance->isCloudApiProvider()) {
            return response()->json([
                'code' => 'provider_disconnect_not_supported',
                'message' => 'A sessão Evolution deve ser desconectada no provedor. O aplicativo não simula uma desconexão remota.',
            ], 422);
        }

        $meta->disconnect($instance);
        $onboarding->channelEvent(
            $request->user()->organization,
            $request->user(),
            'onboarding.channel_disconnected',
            'whatsapp_meta',
            ['instance_id' => $instance->id, 'status' => 'disconnected'],
        );
        PlatformAuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'organization_id' => $request->user()->organization_id,
            'action' => 'whatsapp.meta.disconnected',
            'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(),
            'metadata' => ['whatsapp_instance_id' => $instance->id, 'surface' => 'mobile'],
        ]);

        return response()->json([
            'id' => $instance->id,
            'state' => 'disabled',
            'message' => 'Conexão local removida. Revogue também o aplicativo nas Integrações Comerciais da Meta, quando aplicável.',
        ]);
    }

    /** Keep readiness consistent for reads and legacy transition clients. */
    private function onboardingResponse(Request $request, OnboardingManager $onboarding, OrganizationOnboarding $state): array
    {
        return $this->onboardingPayload($state, $onboarding->diagnostics($request->user()->organization))
            + ['readiness' => app(ProductReadiness::class)->forUser($request->user(), $state)];
    }

    /** @return array<string, mixed> */
    private function onboardingPayload(OrganizationOnboarding $state, array $diagnostics): array
    {
        $completed = array_values((array) data_get($state->metadata, 'completed_steps', []));

        return [
            'status' => $state->status,
            'current_step' => $state->current_step,
            'steps' => collect(OnboardingManager::STEPS)->map(fn (string $step): array => [
                'key' => $step,
                'completed' => in_array($step, $completed, true) || $state->status === 'completed',
                'current' => $state->current_step === $step,
            ])->values(),
            'diagnostics' => $diagnostics,
            'last_error' => $state->last_error,
            'last_activity_at' => $state->last_activity_at?->toISOString(),
        ];
    }

    private function aggregateChannelState($instances): string
    {
        if ($instances->isEmpty()) {
            return 'not_configured';
        }
        if ($instances->contains(fn (WhatsappInstance $instance): bool => $this->channelState($instance) === 'connected')) {
            return 'connected';
        }
        if ($instances->contains(fn (WhatsappInstance $instance): bool => $this->channelState($instance) === 'connecting')) {
            return 'connecting';
        }
        if ($instances->contains(fn (WhatsappInstance $instance): bool => $this->channelState($instance) === 'error')) {
            return 'error';
        }

        return 'attention_required';
    }

    private function channelState(WhatsappInstance $instance): string
    {
        if (! $instance->is_active) {
            return 'disabled';
        }

        return match ($instance->status) {
            'connected' => 'connected',
            'creating', 'pending', 'awaiting_pairing' => 'connecting',
            'error' => 'error',
            'expired', 'disconnected' => 'attention_required',
            default => 'not_configured',
        };
    }
}
