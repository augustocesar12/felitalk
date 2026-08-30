<?php

use App\Jobs\ProcessConversationAttachmentOcr;
use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\ConversationAttachment;
use App\Models\Organization;
use App\Services\AI\ConversationAttachmentOcrService;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\Events\EventCartService;
use App\Services\Privacy\ContactAnonymizationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('events:expire-carts', function (EventCartService $service) {
    $count = $service->expireDue();
    $this->info("Carrinhos de evento expirados: {$count}");
})->purpose('Expira carrinhos de eventos e libera os locks das mesas.');

Schedule::command('events:expire-carts')->everyMinute()->withoutOverlapping();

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
    if (! Schema::hasTable('conversation_attachment_ocr_results')) {
        $this->error('Tabela de OCR ainda nao existe. Rode as migrations antes de enfileirar OCR.');

        return 1;
    }

    if (! $ocrService->isConfigured() && ! $this->option('dry-run')) {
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
        ->when(! $reprocess, function ($query) {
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
    if (! Schema::hasTable('conversation_attachment_transcriptions')) {
        $this->error('Tabela de transcricoes ainda nao existe. Rode as migrations antes de enfileirar.');

        return 1;
    }

    if (! $transcriptionService->isConfigured() && ! $this->option('dry-run')) {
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
        ->when(! $reprocess, fn ($query) => $query->whereDoesntHave('transcription'))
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
