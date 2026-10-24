<?php

use App\Jobs\DeliverDomainEvent;
use App\Jobs\ProcessDomainEvent;
use App\Models\AutomationWebhook;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationSubscription;
use App\Models\PlatformAlert;
use App\Models\SubscriptionInvoice;
use App\Services\Billing\ErproLicenseService;
use App\Services\Billing\PlatformBillingService;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\GovernorStatus;
use App\Services\Operations\MessagingOperationsReport;
use App\Services\Operations\UncertainMessageReconciler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('messaging:dispatch {--limit=100}', function () {
    $limit = min(1000, max(1, (int) $this->option('limit')));
    DomainEvent::where('status', 'pending')->whereNotExists(function ($q) {
        $q->selectRaw('1')->from('domain_events as prior')
            ->whereColumn('prior.organization_id', 'domain_events.organization_id')
            ->whereRaw('(prior.conversation_id = domain_events.conversation_id OR (prior.conversation_id IS NULL AND domain_events.conversation_id IS NULL))')
            ->whereColumn('prior.id', '<', 'domain_events.id')->whereIn('prior.status', ['pending', 'processing', 'failed']);
    })->orderBy('id')->limit($limit)->each(fn ($event) => ProcessDomainEvent::dispatch($event->id, (int) $event->organization_id));
    EventDelivery::where('status', 'pending')->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
        ->whereHas('event')->with('event')->orderBy('id')->limit($limit)->each(fn ($delivery) => DeliverDomainEvent::dispatch(
            $delivery->id,
            (int) $delivery->event->organization_id,
        ));
    $this->info('Eventos e entregas pendentes enviados aos workers.');
});
Schedule::command('messaging:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('messaging:probe {organization?}', function () {
    $org = $this->argument('organization') ? Organization::findOrFail($this->argument('organization')) : Organization::firstOrFail();
    $event = app(DomainEventBus::class)->record($org->id, null, 'internal.health', ['source' => 'operator'], 'probe:'.Str::uuid());
    $this->info('Evento de diagnostico criado: '.$event->event_id.'. Nao envia mensagens ou webhooks.');
});

Artisan::command('messaging:work', function () {
    $lastLicenseSync = 0;
    while (true) {
        $this->call('messaging:dispatch');
        $this->call('queue:work', ['connection' => config('event_engine.connection'), '--queue' => 'events,realtime,automations,default,transcriptions', '--stop-when-empty' => true, '--timeout' => 180, '--tries' => 1]);
        if (time() - $lastLicenseSync > 900) {
            $this->call('erpro:sync');
            $lastLicenseSync = time();
        }
        sleep(2);
    }
})->purpose('Executa o motor local. Em producao, use workers supervisionados separados.');

Artisan::command('automations:engine {organization} {engine : internal or external}', function () {
    $org = Organization::findOrFail($this->argument('organization'));
    if (! in_array($this->argument('engine'), ['internal', 'external'], true)) {
        return 1;
    }
    $hasAuthorizedReceiver = AutomationWebhook::where('organization_id', $org->id)->where('is_active', true)
        ->whereIn('event_name', ['message.received', '*'])->get()
        ->contains(fn ($hook) => app(AutomationEndpointPolicy::class)->accepts($hook->webhook_url));
    if ($this->argument('engine') === 'external' && (! $org->hasFeature('automation_advanced') || ! $hasAuthorizedReceiver)) {
        $this->error('Habilite o modulo de automacoes e cadastre o receptor antes da troca.');

        return 1;
    }
    $org->update(['settings' => array_merge($org->settings ?? [], ['automation_engine' => $this->argument('engine')])]);
    $this->info('Motor de regras atualizado para esta empresa.');
});

Artisan::command('messaging:status', function (MessagingOperationsReport $report) {
    $this->table(['Status', 'Eventos'], DomainEvent::selectRaw('status, count(*) as total')->groupBy('status')->get()->toArray());
    $this->table(['Indicador', 'Total'], collect($report->counts((int) config('health.messaging.stale_message_minutes', 15)))
        ->map(fn ($count, $name) => [$name, $count])->values()->all());
    $this->table(['Status', 'Entregas'], EventDelivery::selectRaw('status, count(*) as total')->groupBy('status')->get()->toArray());
    $this->table(['ID', 'Tipo', 'Organizacao', 'Conversa', 'Estado', 'Idade (min)', 'Bloqueados'],
        DomainEvent::whereIn('status', ['failed', 'processing'])->orderBy('id')->limit(50)->get()
            ->map(fn ($event) => [$event->id, $event->type, $event->organization_id, $event->conversation_id,
                $event->status, $event->created_at?->diffInMinutes(now()),
                $report->blockedEvents()->where('conversation_id', $event->conversation_id)->where('id', '>', $event->id)->count()])->all());
});

Artisan::command('messaging:inspect {id}', function (MessagingOperationsReport $report): int {
    $event = DomainEvent::query()->find((int) $this->argument('id'));
    if (! $event) {
        $this->error('Evento nao encontrado.');

        return 1;
    }
    $message = ConversationMessage::query()->where('organization_id', $event->organization_id)
        ->find($event->payload['message_id'] ?? 0);
    $this->table(['Campo', 'Valor'], [
        ['event_id', $event->id], ['type', $event->type], ['status', $event->status],
        ['organization_id', $event->organization_id], ['conversation_id', $event->conversation_id],
        ['age_minutes', $event->created_at?->diffInMinutes(now())], ['error_class', $event->error],
        ['blocked_later_events', $report->blockedEvents()->where('conversation_id', $event->conversation_id)->where('id', '>', $event->id)->count()],
        ['message_id', $message?->id], ['message_status', $message?->status],
        ['provider', $message?->whatsappInstance?->provider], ['external_message_id', $message?->external_message_id],
        ['delivery_uncertain', $message?->payload['delivery_uncertain'] ?? false],
    ]);
    $this->warn('Read-only. Confirme efeitos parciais no provider antes de messaging:resolve retry|skip.');

    return 0;
});

Artisan::command('messaging:uncertain {--minutes=15} {--limit=100} {--include-failed}', function (MessagingOperationsReport $report): int {
    $minutes = max(1, (int) $this->option('minutes'));
    $limit = min(500, max(1, (int) $this->option('limit')));
    $olderThan = now()->subMinutes($minutes);
    $messages = ConversationMessage::query()->with('whatsappInstance')
        ->where('direction', 'outbound')
        ->where(function ($query) use ($olderThan): void {
            $query->where('payload->delivery_uncertain', true)
                ->orWhere(fn ($query) => $query->whereIn('status', ['sending', 'pending'])->where('created_at', '<', $olderThan));
            if ($this->option('include-failed')) {
                $query->orWhere('status', 'failed');
            }
        })->orderBy('id')->limit($limit)->get();
    $this->table(['ID', 'Organizacao', 'Conversa', 'Provider', 'Estado', 'External ID', 'Idade (min)', 'Incerto', 'Erro seguro'],
        $messages->map(fn ($message) => [$message->id, $message->organization_id, $message->conversation_id,
            $message->whatsappInstance?->provider, $message->status, $message->external_message_id,
            $message->created_at?->diffInMinutes(now()), $message->payload['delivery_uncertain'] ?? false,
            data_get($message->payload, 'send_error.reason') ?: data_get($message->payload, 'send_error.status') ?: 'n/a'])->all());
    $this->line('Mensagens failed totais: '.$report->counts($minutes)['failed_messages']);
    $this->warn('Nenhuma mensagem incerta deve ser reenviada sem inspecao humana no provider.');

    return 0;
});

Artisan::command('messaging:health', function (MessagingOperationsReport $report): int {
    $counts = $report->counts((int) config('health.messaging.stale_message_minutes', 15));
    $limits = [
        'failed_events' => 'failed_events_threshold', 'blocked_events' => 'blocked_events_threshold',
        'uncertain_messages' => 'uncertain_messages_threshold',
        'stale_sending' => 'stale_messages_threshold', 'stale_pending' => 'stale_messages_threshold',
    ];
    $breaches = [];
    foreach ($limits as $name => $setting) {
        $threshold = max(1, (int) config('health.messaging.'.$setting, 1));
        if ($counts[$name] >= $threshold) {
            $breaches[$name] = $counts[$name];
        }
    }
    $this->line((string) json_encode(['status' => $breaches ? 'attention_required' : 'ok', 'counts' => $counts, 'breaches' => $breaches]));
    if ($breaches) {
        Log::warning('Messaging operational thresholds exceeded.', ['breaches' => $breaches]);
    }

    return $breaches ? 1 : 0;
});
Schedule::command('messaging:health')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('messaging:resolve {id} {action : retry or skip}', function () {
    $event = DomainEvent::findOrFail($this->argument('id'));
    if (! in_array($event->status, ['failed', 'processing'], true) || ! in_array($this->argument('action'), ['retry', 'skip'], true)) {
        return 1;
    }
    if ($event->type === 'message.send_requested' && $this->argument('action') === 'retry') {
        $message = ConversationMessage::query()
            ->where('organization_id', $event->organization_id)
            ->where('conversation_id', $event->conversation_id)
            ->whereKey($event->payload['message_id'] ?? 0)->first();
        $attempts = (int) data_get($message?->payload, 'governor_failure.attempts', 0);
        $maximum = max(1, (int) config('message_governor.retry.max_attempts', 2));
        if ($event->status !== 'failed' || ! $message || $message->direction !== 'outbound'
            || $message->status !== 'pending' || $message->governor_status !== GovernorStatus::EvaluationFailed->value
            || ($message->send_attempts > 0 && data_get($message->payload, 'governor_failure.stage') !== 'safety_revalidation_failed')
            || $message->external_message_id
            || data_get($message->payload, 'delivery_uncertain', false)
            || data_get($message->payload, 'requires_reconciliation', false)
            || $attempts < 1 || $attempts >= $maximum) {
            $this->error('Retry negado: apenas falha comprovada antes do provider, abaixo do limite, pode ser reavaliada.');

            return 1;
        }
    }
    $event->update(['status' => $this->argument('action') === 'retry' ? 'pending' : 'completed', 'error' => null]);
    $this->info('Evento atualizado. Retry pode repetir efeitos parciais: confira o historico antes.');
});

Artisan::command('messaging:reconcile {id} {outcome : delivered or not_sent} {--operator=} {--evidence=} {--external-id=} {--confirm}', function (UncertainMessageReconciler $reconciler): int {
    if (! $this->option('confirm')) {
        $this->error('Nenhuma alteracao realizada. Confirme o resultado no provider e use --confirm com referencia de evidencia.');

        return 1;
    }

    try {
        $reconciler->reconcile(
            (int) $this->argument('id'),
            (string) $this->argument('outcome'),
            (string) $this->option('operator'),
            (string) $this->option('evidence'),
            $this->option('external-id') ?: null,
        );
    } catch (InvalidArgumentException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info('Conciliacao registrada com auditoria. Nenhum envio foi disparado.');

    return 0;
})->purpose('Concilia um envio incerto somente apos comprovacao externa e sem retransmitir.');

Artisan::command('integrations:grant {client_id} {permission}', function () {
    if (! in_array($this->argument('permission'), ['read', 'messages:send', 'crm:write'], true)) {
        return 1;
    }
    $app = IntegrationApplication::where('client_id', $this->argument('client_id'))->firstOrFail();
    $app->update(['permissions' => array_values(array_unique(array_merge($app->permissions ?? [], [$this->argument('permission')])))]);
    $this->info('Permissao adicionada.');
});

Artisan::command('automations:subscribe {organization} {event} {url}', function () {
    $org = Organization::findOrFail($this->argument('organization'));
    $url = $this->argument('url');
    if (! app(AutomationEndpointPolicy::class)->accepts($url)) {
        $this->error('Use HTTPS e cadastre o host em AUTOMATION_WEBHOOK_HOSTS.');

        return 1;
    }
    $secret = $this->secret('Segredo HMAC compartilhado com o receptor (minimo 32 caracteres)');
    if (strlen((string) $secret) < 32) {
        return 1;
    }
    AutomationWebhook::updateOrCreate(['organization_id' => $org->id, 'event_name' => $this->argument('event'), 'webhook_url' => $url], ['secret' => $secret, 'is_active' => true]);
    $this->info('Assinatura de eventos cadastrada.');
});

Artisan::command('erpro:bind {organization} {tenant} {app_slug} {installation_uuid}', function () {
    $org = Organization::findOrFail($this->argument('organization'));
    if (! Str::isUuid($this->argument('installation_uuid'))) {
        return 1;
    }
    $c = ['app_slug' => $this->argument('app_slug'), 'installation_uuid' => $this->argument('installation_uuid'),
        'client_id' => $this->ask('ERPro client ID'), 'client_secret' => $this->secret('ERPro client secret'), 'license_key' => $this->secret('ERPro license key')];
    if (in_array(null, $c, true) || in_array('', $c, true)) {
        return 1;
    }
    $license = OrganizationLicense::updateOrCreate(['organization_id' => $org->id], [
        'deployment_type' => 'dedicated_installation',
        'erpro_tenant_id' => $this->argument('tenant'),
        'credentials' => $c,
        'snapshot' => null,
        'status' => 'pending_activation',
        'checked_at' => null,
        'last_check_attempt_at' => null,
        'last_validated_at' => null,
        'last_failed_at' => null,
        'last_error' => null,
        'valid_until' => null,
    ]);
    $org->update(['licensing_status' => 'pending_activation']);
    $result = app(ErproLicenseService::class)->refresh($license, true);
    $this->info('Vinculo salvo. Validacao: '.(($result->snapshot['valid'] ?? false) ? 'valida' : 'negada/indisponivel'));
});

Artisan::command('erpro:bind-saas {organization}', function () {
    $org = Organization::findOrFail($this->argument('organization'));
    $org->licensing_external_id ??= (string) Str::uuid();
    $org->licensing_status = 'pending_activation';
    $org->save();

    $license = OrganizationLicense::updateOrCreate(['organization_id' => $org->id], [
        'deployment_type' => 'saas_multitenant',
        'erpro_tenant_id' => $org->licensing_external_id,
        'credentials' => [],
        'snapshot' => null,
        'status' => 'pending_activation',
        'checked_at' => null,
        'last_check_attempt_at' => null,
        'last_validated_at' => null,
        'last_failed_at' => null,
        'last_error' => null,
        'valid_until' => null,
    ]);

    $result = app(ErproLicenseService::class)->refresh($license, true);
    $this->info('Vinculo SaaS salvo para tenant '.$org->licensing_external_id.'. Validacao: '.(($result->snapshot['valid'] ?? false) ? 'valida' : 'negada/indisponivel'));
});

Artisan::command('erpro:sync {--organization=}', function () {
    OrganizationLicense::when($this->option('organization'), fn ($q) => $q->where('organization_id', $this->option('organization')))
        ->each(fn ($license) => app(ErproLicenseService::class)->refresh($license, true));
    $this->info('Licencas verificadas.');
});
Schedule::command('erpro:sync')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('automations:audit-credentials', function () {
    IntegrationApplication::where('is_active', true)->whereNotNull('expires_at')->where('expires_at', '<=', now()->addDays(7))
        ->each(function ($application) {
            PlatformAlert::firstOrCreate([
                'organization_id' => $application->organization_id,
                'type' => 'automation.credential_expiring',
                'resolved_at' => null,
            ], [
                'severity' => $application->expires_at->isPast() ? 'critical' : 'warning',
                'title' => 'Credencial n8n próxima do vencimento',
                'message' => $application->name.' expira em '.$application->expires_at->format('d/m/Y H:i').'.',
                'metadata' => ['application_id' => $application->id],
            ]);
        });
    $this->info('Credenciais de automação auditadas.');
});
Schedule::command('automations:audit-credentials')->daily()->withoutOverlapping();

Artisan::command('billing:renew', function (PlatformBillingService $billing) {
    SubscriptionInvoice::query()
        ->whereIn('status', ['pending', 'processing'])
        ->where('due_at', '<', now())
        ->update(['status' => 'expired']);
    OrganizationSubscription::query()
        ->where('status', 'active')
        ->where('current_period_end', '<', now())
        ->update(['status' => 'past_due', 'grace_until' => now()->addDays(7)]);
    OrganizationSubscription::query()
        ->where('status', 'past_due')
        ->where('grace_until', '<', now())
        ->get()
        ->each(function ($subscription) use ($billing): void {
            $subscription->update(['status' => 'suspended']);
            $billing->revokeLegacyPlan($subscription);
        });
    OrganizationSubscription::query()
        ->where('auto_renew', true)
        ->whereIn('status', ['active', 'past_due'])
        ->where(fn ($query) => $query->whereNull('current_period_end')->orWhere('current_period_end', '<=', now()->addDays(5)))
        ->each(function ($subscription) use ($billing) {
            if ($subscription->invoices()->whereIn('status', ['processing', 'pending'])->exists()) {
                return;
            }

            try {
                $billing->issue($subscription);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    $this->info('Renovações processadas.');
});
Schedule::command('billing:renew')->dailyAt('06:00')->withoutOverlapping();
