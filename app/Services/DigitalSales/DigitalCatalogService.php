<?php

namespace App\Services\DigitalSales;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final readonly class DigitalCatalogService
{
    public function __construct(private StorageQuotaService $quota) {}

    public function createProduct(int $organizationId, array $data, UploadedFile $file): DigitalProduct
    {
        $bytes = (int) $file->getSize();
        $uuid = $this->quota->reserve($organizationId, $bytes);
        $disk = (string) config('digital_sales.disk', 'r2');
        $path = "organizations/{$uuid}/digital-products/".Str::uuid().'.pdf';
        $written = false;
        try {
            $written = Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path)) !== false;
            if (! $written) {
                throw new RuntimeException('Falha ao armazenar o PDF.');
            }

            return DB::transaction(function () use ($organizationId, $data, $disk, $path, $bytes) {
                $product = DigitalProduct::create([
                    'organization_id' => $organizationId,
                    'name' => $data['name'],
                    'description' => $data['description'] ?? null,
                    'price_cents' => $data['price_cents'],
                    'storage_disk' => $disk,
                    'storage_path' => $path,
                    'size_bytes' => $bytes,
                    'is_active' => true,
                ]);
                $this->quota->commit($organizationId, $bytes);

                return $product;
            });
        } catch (Throwable $e) {
            if ($written) {
                try {
                    Storage::disk($disk)->delete($path);
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            $this->quota->release($organizationId, $bytes);
            throw $e;
        }
    }

    public function createOrder(int $organizationId, ?int $userId, array $buyer, array $productIds): DigitalOrder
    {
        return DB::transaction(function () use ($organizationId, $userId, $buyer, $productIds) {
            $ids = array_values(array_unique($productIds));
            $products = DigitalProduct::query()->where('organization_id', $organizationId)
                ->where('is_active', true)->whereIn('id', $ids)->lockForUpdate()->get();
            if ($products->isEmpty() || $products->count() !== count($ids)) {
                throw new RuntimeException('Produto indisponível para esta empresa.');
            }
            $order = DigitalOrder::create([
                'public_id' => (string) Str::uuid(),
                'organization_id' => $organizationId,
                'created_by' => $userId,
                'buyer_name' => $buyer['name'],
                'buyer_email' => isset($buyer['email']) && trim($buyer['email']) !== '' ? mb_strtolower(trim($buyer['email'])) : null,
                'buyer_phone' => $buyer['phone'] ?? null,
                'status' => 'pending',
                'total_cents' => $products->sum('price_cents'),
            ]);
            foreach ($products as $product) {
                $order->items()->create([
                    'digital_product_id' => $product->id,
                    'product_name' => $product->name,
                    'price_cents' => $product->price_cents,
                ]);
            }

            return $order;
        });
    }

    public function grantCourtesy(int $organizationId, int $userId, int $productId, string $email, string $reason, ?string $expiresAt): DigitalAccessGrant
    {
        $product = DigitalProduct::query()->where('organization_id', $organizationId)
            ->where('is_active', true)->findOrFail($productId);

        return DigitalAccessGrant::create([
            'public_id' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'digital_product_id' => $product->id,
            'granted_by' => $userId,
            'buyer_email' => mb_strtolower(trim($email)),
            'source' => 'courtesy',
            'reason' => $reason,
            'expires_at' => $expiresAt,
        ]);
    }
}
