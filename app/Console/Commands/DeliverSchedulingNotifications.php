<?php

namespace App\Console\Commands;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\User;
use App\Services\Features\EntitlementService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Mobile\FcmPushSender;
use App\Services\Mobile\MobileAccessPolicy;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\ServicesAutomationPolicy;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeliverSchedulingNotifications extends Command
{
    protected $signature = 'scheduling:deliver-notifications {--dry-run}';

    protected $description = 'Processa push de novos agendamentos e lembretes guiados pelo FeliTalk';

    public function handle(ErproSchedulingClient $erpro, TenantContext $tenants): int
    {
        $ids = config('mobile.scheduling_notification_organizations', []);
        if ($ids === [] || (! config('mobile.scheduling_push_enabled') && ! config('mobile.scheduling_reminders_enabled'))) {
            $this->info('Notificações de agenda desabilitadas.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->info('Dry-run: '.count($ids).' organizações configuradas; nenhuma consulta ou entrega efetuada.');

            return self::SUCCESS;
        }

        $failed = false;
        Organization::query()->whereIn('id', $ids)->where('is_active', true)->each(function (Organization $organization) use ($erpro, $tenants, &$failed): void {
            try {
                if (! $organization->isCommerciallyAuthorized() || ! app(EntitlementService::class)->allows($organization, 'scheduling.enabled')) {
                    return;
                }
                $tenants->run((int) $organization->id, function () use ($organization, $erpro): void {
                    $events = $erpro->postForAutomation($organization, 'notifications/poll', [], 'notification-poll:'.now()->format('YmdHi'));
                    foreach ($events['data'] ?? [] as $event) {
                        try {
                            $result = match ($event['channel'] ?? null) {
                                'push' => config('mobile.scheduling_push_enabled') ? $this->push($organization, $event) : null,
                                'whatsapp' => config('mobile.scheduling_reminders_enabled') ? $this->reminder($organization, $event) : null,
                                default => null,
                            };
                            if ($result !== null) {
                                $erpro->postForAutomation($organization, 'notifications/'.(int) $event['id'].'/result',
                                    $result, 'notification-result:'.$event['key']);
                            }
                        } catch (Throwable $exception) {
                            Log::warning('scheduling.notification_processing_failed', [
                                'organization_id' => $organization->id, 'delivery_id' => $event['id'] ?? null,
                                'exception' => $exception::class,
                            ]);
                        }
                    }
                });
            } catch (Throwable $exception) {
                $failed = true;
                Log::warning('scheduling.notification_poll_failed', ['organization_id' => $organization->id, 'exception' => $exception::class]);
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function push(Organization $organization, array $event): array
    {
        $reference = filled($event['professional_user_id'] ?? null) ? ExternalReference::query()->where([
            'organization_id' => $organization->id, 'entity_type' => User::class,
            'system' => 'erpro', 'resource_type' => 'user', 'external_id' => $event['professional_user_id'],
        ])->first() : null;
        $users = User::query()->where('organization_id', $organization->id)->where('is_active', true)
            ->where(function ($query) use ($reference): void {
                $query->where('role', User::ROLE_ADMIN);
                if ($reference) {
                    $query->orWhere('id', $reference->entity_id);
                }
            })->get()->filter(fn (User $user) => app(MobileAccessPolicy::class)->allows($user));
        $devices = DB::table('mobile_push_devices')->where('organization_id', $organization->id)
            ->whereIn('user_id', $users->pluck('id'))->where('last_seen_at', '>=', now()->subDays(30))
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('personal_access_tokens')
                    ->whereColumn('personal_access_tokens.id', 'mobile_push_devices.access_token_id')
                    ->whereColumn('personal_access_tokens.tokenable_id', 'mobile_push_devices.user_id')
                    ->where('personal_access_tokens.tokenable_type', (new User)->getMorphClass());
            })->get();
        if ($devices->isEmpty()) {
            return ['status' => 'skipped', 'reason' => 'no_registered_devices'];
        }
        $accepted = 0;
        foreach ($devices as $device) {
            $key = ['organization_id' => $organization->id, 'event_key' => $event['key'], 'device_key' => $device->token_hash];
            $created = DB::table('mobile_push_deliveries')->insertOrIgnore([...$key, 'status' => 'sending', 'created_at' => now(), 'updated_at' => now()]);
            if ($created === 0) {
                $accepted += DB::table('mobile_push_deliveries')->where($key)->value('status') === 'accepted' ? 1 : 0;

                continue;
            }
            try {
                $status = app(FcmPushSender::class)->send(Crypt::decryptString($device->token), $event['key']);
            } catch (Throwable $exception) {
                $status = 'uncertain';
                Log::warning('scheduling.push_uncertain', ['organization_id' => $organization->id, 'exception' => $exception::class]);
            }
            DB::table('mobile_push_deliveries')->where($key)->update(['status' => $status, 'updated_at' => now()]);
            if ($status === 'unregistered') {
                DB::table('mobile_push_devices')->where('id', $device->id)->where('token_hash', $device->token_hash)->delete();
            }
            $accepted += $status === 'accepted' ? 1 : 0;
        }

        return $accepted === $devices->count()
            ? ['status' => 'sent']
            : ['status' => 'failed', 'reason' => $accepted > 0 ? 'partial_push_acceptance' : 'push_not_confirmed'];
    }

    private function reminder(Organization $organization, array $event): ?array
    {
        $conversation = Conversation::query()->where('organization_id', $organization->id)->find((int) $event['conversation_id']);
        if (! $conversation || (string) $conversation->contact_id !== (string) $event['contact_id']
            || $conversation->isInternalPortal()) {
            return ['status' => 'skipped', 'reason' => 'conversation_mismatch'];
        }
        $link = ExternalReference::query()->where([
            'organization_id' => $organization->id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro',
            'resource_type' => 'customer', 'external_id' => $event['customer_id'],
        ])->first();
        if (! $link || ! app(ServicesAutomationPolicy::class)->accepts($conversation)
            || app(ServicesAutomationPolicy::class)->hasActiveHumanHandoff($conversation)) {
            return ['status' => 'skipped', 'reason' => 'automation_or_contact_not_authorized'];
        }
        // The existing Meta adapter supports text, not approved utility templates.
        if ($conversation->whatsappInstance?->isCloudApiProvider()
            && ! $conversation->messages()->where('direction', 'inbound')->where('created_at', '>=', now()->subHours(23))->exists()) {
            return ['status' => 'skipped', 'reason' => 'meta_utility_template_required'];
        }
        $outbound = app(OutboundIntentService::class);
        $message = $outbound->createSystemText(
            $conversation,
            'Lembrete: seu agendamento de '.($event['service_name'] ?? 'serviço').' está marcado para '.$event['starts_at_local'].'.',
            OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional,
            ['source' => 'scheduling_reminder', 'appointment_id' => $event['appointment_id']],
            idempotencyKey: 'scheduling-reminder:'.$event['key'],
        );
        if (in_array($message->status, ['sent', 'delivered', 'read'], true)) {
            return ['status' => 'sent', 'reference' => (string) $message->id];
        }
        if (in_array($message->status, ['failed', 'suppressed'], true)) {
            return ['status' => 'failed', 'reference' => (string) $message->id, 'reason' => 'outbound_'.$message->status];
        }
        if ($message->status === 'pending' && $message->governor_status === null) {
            $outbound->request($message);
        }

        return null;
    }
}
