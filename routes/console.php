<?php

use App\Models\Organization;
use App\Services\Privacy\ContactAnonymizationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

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
            $service->anonymize($contact, null, 'Retencao automatizada apos ' . $days . ' dias');
            $total++;
        }
    }

    $this->info("Contatos anonimizados: {$total}");
})->purpose('Anonimiza contatos cujo historico encerrado ultrapassou a politica de retencao.');
