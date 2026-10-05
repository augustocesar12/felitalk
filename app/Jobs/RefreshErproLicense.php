<?php

namespace App\Jobs;

use App\Models\ErproLicenseEvent;
use App\Models\OrganizationLicense;
use App\Services\Billing\ErproLicenseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshErproLicense implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public int $licenseId,
        public ?string $queuedKey = null,
        public ?int $eventId = null,
    ) {}

    public function handle(ErproLicenseService $service): void
    {
        $event = $this->claimEvent();
        if ($this->eventId && ! $event) {
            return;
        }

        try {
            $license = OrganizationLicense::query()->find($this->licenseId);
            if ($license) {
                $service->refresh($license, true, (bool) $event);
                $event?->update(['status' => 'applied']);
            } elseif ($event) {
                $event->update(['status' => 'license_binding_missing']);
            }
        } catch (Throwable $exception) {
            $event?->update(['status' => 'accepted']);

            throw $exception;
        } finally {
            if ($this->queuedKey) {
                Cache::forget($this->queuedKey);
            }
        }
    }

    private function claimEvent(): ?ErproLicenseEvent
    {
        if (! $this->eventId) {
            return null;
        }

        $staleBefore = now()->subMinutes(5);
        $claimed = ErproLicenseEvent::query()
            ->whereKey($this->eventId)
            ->where(function ($query) use ($staleBefore): void {
                $query->where('status', 'accepted')
                    ->orWhere(fn ($stale) => $stale->where('status', 'processing')->where('updated_at', '<=', $staleBefore));
            })
            ->update(['status' => 'processing', 'updated_at' => now()]);

        return $claimed === 1 ? ErproLicenseEvent::query()->find($this->eventId) : null;
    }
}
