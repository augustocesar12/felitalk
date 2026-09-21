<?php

namespace App\Jobs;

use App\Models\OrganizationLicense;
use App\Services\Billing\ErproLicenseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class RefreshErproLicense implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $licenseId, public ?string $queuedKey = null) {}

    public function handle(ErproLicenseService $service): void
    {
        try {
            $license = OrganizationLicense::query()->find($this->licenseId);
            if ($license) {
                $service->refresh($license, true);
            }
        } finally {
            if ($this->queuedKey) {
                Cache::forget($this->queuedKey);
            }
        }
    }
}
