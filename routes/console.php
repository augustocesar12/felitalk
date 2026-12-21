<?php

use App\Jobs\ProcessConversationAttachmentOcr;
use App\Jobs\ProcessConversationAudioTranscription;
use App\Jobs\RecordWorkerHeartbeat;
use App\Jobs\RefreshErproLicense;
use App\Models\ConversationAttachment;
use App\Models\ErproLicenseEvent;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\User;
use App\Services\AI\ConversationAttachmentOcrService;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\DigitalSales\DigitalPdfWatermark;
use App\Services\Events\EventCartService;
use App\Services\Operations\ReadinessProbe;
use App\Services\Privacy\ContactAnonymizationService;
use App\Services\Realtime\RealtimeLatencyReport;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require __DIR__.'/event-engine.php';
require __DIR__.'/platform-console.php';

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('health:ready {--json}', function (ReadinessProbe $probe): int {
    $result = $probe->run();

    if ($this->option('json')) {
        $this->line((string) json_encode([
            'status' => $result['ready'] ? 'ready' : 'not_ready',
            'checks' => $result['checks'],
        ], JSON_UNESCAPED_SLASHES));
    } else {
        foreach ($result['checks'] as $name => $check) {
            $this->line(sprintf('%s: %s (%d ms)', $name, $check['status'], $check['latency_ms']));
        }

        $this->{$result['ready'] ? 'info' : 'error'}($result['ready'] ? 'READY' : 'NOT READY');
    }

    return $result['ready'] ? 0 : 1;
})->purpose('Verifica se as dependencias obrigatorias estao prontas sem expor configuracao sensivel.');

Artisan::command('realtime:latency-report {--hours=24}', function (RealtimeLatencyReport $report): int {
    $result = $report->generate(max(1, (int) $this->option('hours')));
    $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return 0;
})->purpose('Calcula p50, p95 e p99 da cadeia realtime usando telemetria segura.');

Artisan::command('integrations:create {organization} {name} {origin} {--manage}', function () {
    $organization = Organization::findOrFail($this->argument('organization'));
    $origin = rtrim($this->argument('origin'), '/');
    $valid = preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)
        || (app()->environment('local', 'testing') && preg_match('~^http://(localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$~D', $origin));
    if ($valid === false) {
        $this->error('Informe uma origem HTTPS exata, sem caminho ou curingas.');

        return 1;
    }
    $secret = Str::random(64);
    $client = IntegrationApplication::create([
        'organization_id' => $organization->id,
        'name' => $this->argument('name'),
        'client_id' => (string) Str::uuid(),
        'secret_hash' => hash('sha256', $secret),
        'allowed_origins' => [$origin],
        'permissions' => $this->option('manage') ? ['read', 'reply', 'manage'] : ['read', 'reply'],
    ]);
    $this->info('Client ID: '.$client->client_id);
    $this->warn('Guarde o segredo no backend do sistema externo. Ele será exibido somente agora.');
    $this->line('Secret: '.$secret);
})->purpose('Cadastra uma aplicacao externa autorizada a incorporar atendimentos.');

Artisan::command('integrations:link-user {client_id} {external_user_id} {user_id}', function () {
    $app = IntegrationApplication::where('client_id', $this->argument('client_id'))->firstOrFail();
    $user = User::where('organization_id', $app->organization_id)->where('is_active', true)->findOrFail($this->argument('user_id'));
    $externalId = $this->argument('external_user_id');
    if (mb_strlen($externalId) > 150) {
        $this->error('Identificador externo muito longo.');

        return 1;
    }
    $existing = $app->identities()->where('external_user_id', $externalId)->first();
    if ($existing && $existing->user_id !== $user->id) {
        $this->error('Identificador já vinculado a outro usuário.');

        return 1;
    }
    $app->identities()->firstOrCreate(['external_user_id' => $externalId], ['user_id' => $user->id]);
    $this->info('Usuário vinculado com as permissões existentes no ETEC-Pro.');
})->purpose('Vincula uma identidade externa a um usuario existente, sem elevar privilegios.');

Artisan::command('integrations:revoke {client_id}', function () {
    IntegrationApplication::where('client_id', $this->argument('client_id'))->firstOrFail()->update(['is_active' => false]);
    $this->info('Aplicação revogada. As sessões incorporadas também perderam o acesso.');
})->purpose('Revoga uma aplicacao e suas sessoes incorporadas.');

Artisan::command('events:expire-carts', function (EventCartService $service) {
    $count = $service->expireDue();
    $this->info("Carrinhos de evento expirados: {$count}");
})->purpose('Expira carrinhos de eventos e libera os locks das mesas.');

Schedule::command('events:expire-carts')->everyMinute()->withoutOverlapping();
Schedule::command('scheduling:deliver-notifications')->everyMinute()->withoutOverlapping(10);
Schedule::command('attachments:retry-deletions --limit=100')
    ->everyFifteenMinutes()
    ->withoutOverlapping();
Schedule::command('attachments:retry-pending --limit=100')
    ->hourly()
    ->withoutOverlapping();
Schedule::call(fn () => Cache::forever('health:scheduler:last_seen', now()->toISOString()))
    ->name('health-scheduler-heartbeat')->everyMinute();

Artisan::command('licensing:refresh-events {--limit=100}', function (): int {
    $events = ErproLicenseEvent::query()
        ->where(function ($query): void {
            $query->where('status', 'accepted')
                ->orWhere(fn ($stale) => $stale->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(5)));
        })
        ->whereNotNull('organization_id')
        ->orderBy('id')
        ->limit(min(1000, max(1, (int) $this->option('limit'))))
        ->get();

    foreach ($events as $event) {
        $licenseId = $event->organization?->license?->id;
        if (empty($licenseId)) {
            $event->update(['status' => 'license_binding_missing']);

            continue;
        }

        try {
            RefreshErproLicense::dispatchSync($licenseId, null, $event->id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    return 0;
})->purpose('Reconcilia eventos de licenciamento aceitos que ainda nao foram aplicados.');

Schedule::command('licensing:refresh-events')->everyMinute()->withoutOverlapping();
foreach (['event_worker', 'realtime_worker', 'automation_worker', 'background_worker', 'payment_worker', 'transcription_worker'] as $worker) {
    if ($worker === 'realtime_worker' && (bool) config('realtime.broadcast_enabled', false) === false) {
        continue;
    }
    if (in_array($worker, ['background_worker', 'payment_worker', 'transcription_worker'], true) && (bool) config('health.readiness.'.$worker) === false) {
        continue;
    }
    Schedule::job(new RecordWorkerHeartbeat($worker))
        ->name('health-'.$worker.'-heartbeat')
        ->everyMinute();
}

Artisan::command('privacy:anonymize-retained-contacts {--organization_id=} {--days=}', function (ContactAnonymizationService $service) {
    $days = (int) ($this->option('days') ?: env('PRIVACY_CONTACT_RETENTION_DAYS', 365));
    $organizationId = $this->option('organization_id');

    $organizations = Organization::query()
        ->when($organizationId, fn ($query) => $query->where('id', (int) $organizationId))
        ->get();

    $total = 0;

    foreach ($organizations as $organization) {
        $eligibleContacts = $service->eligibleForRetention($organization->id, $days);

        foreach ($eligibleContacts as $contact) {
            $service->anonymize($contact, null, 'Retencao automatizada apos '.$days.' dias');
            $total++;
        }
    }

    $this->info("Contatos anonimizados: {$total}");
})->purpose('Anonimiza contatos cujo historico encerrado ultrapassou a politica de retencao.');

Artisan::command('attachments:queue-ocr {--organization_id=} {--limit=500} {--dry-run} {--reprocess}', function (ConversationAttachmentOcrService $ocrService) {
    if (Schema::hasTable('conversation_attachment_ocr_results') === false) {
        $this->error('Tabela de OCR ainda nao existe. Rode as migrations antes de enfileirar OCR.');

        return 1;
    }

    if ($ocrService->isConfigured() === false && (bool) $this->option('dry-run') === false) {
        $this->error('OCR OpenAI desativado ou sem OPENAI_API_KEY. Configure antes de enfileirar.');

        return 1;
    }

    $organizationId = $this->option('organization_id');
    $limit = max(1, min(5000, (int) $this->option('limit')));
    $reprocess = (bool) $this->option('reprocess');

    $attachments = ConversationAttachment::query()
        ->with('ocrResult')
        ->where('direction', 'inbound')
        ->when($organizationId, fn ($query) => $query->where('organization_id', (int) $organizationId))
        ->where(function ($query) {
            $query->where('media_type', 'image')
                ->orWhere(function ($documentQuery) {
                    $documentQuery
                        ->where('media_type', 'document')
                        ->where('mime_type', 'like', 'application/pdf%');
                });
        })
        ->when($reprocess === false, function ($query) {
            $query->whereDoesntHave('ocrResult');
        })
        ->latest('id')
        ->limit($limit)
        ->get()
        ->filter(fn (ConversationAttachment $attachment) => $ocrService->isEligible($attachment))
        ->values();

    if ($this->option('dry-run')) {
        $this->info(($reprocess ? 'Anexos elegiveis para reprocessamento OCR: ' : 'Anexos elegiveis para OCR: ').$attachments->count());

        return 0;
    }

    foreach ($attachments as $attachment) {
        ProcessConversationAttachmentOcr::dispatch($attachment->id, $reprocess);
    }

    $this->info(($reprocess ? 'Anexos enfileirados para reprocessamento OCR: ' : 'Anexos enfileirados para OCR: ').$attachments->count());

    return 0;
})->purpose('Enfileira OCR OpenAI para anexos recebidos elegiveis que ainda nao foram processados.');

Artisan::command('attachments:queue-transcriptions {--organization_id=} {--limit=500} {--dry-run} {--reprocess}', function (ConversationAudioTranscriptionService $transcriptionService) {
    if (Schema::hasTable('conversation_attachment_transcriptions') === false) {
        $this->error('Tabela de transcricoes ainda nao existe. Rode as migrations antes de enfileirar.');

        return 1;
    }

    if ($transcriptionService->isConfigured() === false && (bool) $this->option('dry-run') === false) {
        $this->error('Transcricao OpenAI desativada ou sem OPENAI_API_KEY. Configure antes de enfileirar.');

        return 1;
    }

    $organizationId = $this->option('organization_id');
    $limit = max(1, min(5000, (int) $this->option('limit')));
    $reprocess = (bool) $this->option('reprocess');

    $attachments = ConversationAttachment::query()
        ->with('transcription')
        ->where('direction', 'inbound')
        ->where('media_type', 'audio')
        ->when($organizationId, fn ($query) => $query->where('organization_id', (int) $organizationId))
        ->when($reprocess === false, fn ($query) => $query->whereDoesntHave('transcription'))
        ->latest('id')
        ->limit($limit)
        ->get()
        ->filter(fn (ConversationAttachment $attachment) => $transcriptionService->isEligible($attachment))
        ->values();

    if ($this->option('dry-run')) {
        $this->info(($reprocess ? 'Audios elegiveis para retranscricao: ' : 'Audios elegiveis para transcricao: ').$attachments->count());

        return 0;
    }

    foreach ($attachments as $attachment) {
        ProcessConversationAudioTranscription::dispatch($attachment->id, $reprocess);
    }

    $this->info(($reprocess ? 'Audios enfileirados para retranscricao: ' : 'Audios enfileirados para transcricao: ').$attachments->count());

    return 0;
})->purpose('Enfileira a transcricao OpenAI de audios recebidos, inclusive para processamento retroativo.');

Artisan::command('digital-sales:prune-watermarks', function (DigitalPdfWatermark $watermark) {
    $this->info('PDFs temporários removidos: '.$watermark->prune());
})->purpose('Remove PDFs personalizados expirados do cache privado.');

Schedule::command('digital-sales:prune-watermarks')->hourly()->withoutOverlapping();
