<?php

namespace App\Jobs;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Services\DigitalSales\DigitalPdfWatermark;
use App\Services\DigitalSales\DigitalPortalAccess;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class PrepareDigitalPdf implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public int $organizationId, public int $grantId, public int $productId) {}

    public function uniqueId(): string
    {
        return $this->organizationId.':'.$this->grantId.':'.$this->productId;
    }

    public function statusKey(): string
    {
        return 'digital-pdf:failure:'.hash('sha256', $this->uniqueId());
    }

    public function failed(?Throwable $exception): void
    {
        Cache::put($this->statusKey(), true, now()->addMinutes(10));
        Log::warning('Digital PDF preparation failed after retries', [
            'organization_id' => $this->organizationId,
            'grant_id' => $this->grantId,
            'product_id' => $this->productId,
            'error_type' => $exception ? $exception::class : 'unknown',
        ]);
    }

    public function handle(DigitalPdfWatermark $pdf, DigitalPortalAccess $access): void
    {
        $grant = DigitalAccessGrant::where('organization_id', $this->organizationId)->find($this->grantId);
        $product = DigitalProduct::where('organization_id', $this->organizationId)->find($this->productId);
        if (! $grant || ! $product || $product->isBundle()
            || ! Organization::whereKey($this->organizationId)->where('is_active', true)->exists()
            || ! $access->usable($grant)) {
            return;
        }

        $parent = DigitalProduct::where('organization_id', $this->organizationId)->find($grant->digital_product_id);
        if (! $parent || ($parent->isBundle()
            ? ! $parent->components()->where('digital_products.organization_id', $this->organizationId)
                ->where('digital_products.id', $this->productId)->exists()
            : (int) $parent->id !== $this->productId)) {
            return;
        }

        $pdf->prepare($grant, $product);
        Cache::forget($this->statusKey());
    }
}
