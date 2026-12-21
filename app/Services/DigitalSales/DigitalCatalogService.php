<?php

namespace App\Services\DigitalSales;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
                    'kind' => 'file',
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

    public function createBundle(int $organizationId, array $data, array $componentIds): DigitalProduct
    {
        return DB::transaction(function () use ($organizationId, $data, $componentIds) {
            $ids = $this->validateComponents($organizationId, $componentIds);
            $bundle = DigitalProduct::create([
                'organization_id' => $organizationId,
                'kind' => 'bundle',
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'price_cents' => $data['price_cents'],
                'storage_disk' => (string) config('digital_sales.disk', 'r2'),
                'storage_path' => '',
                'size_bytes' => 0,
                'is_active' => true,
            ]);
            $bundle->components()->sync($this->positions($ids));

            return $bundle;
        });
    }

    private function positions(array $ids): array
    {
        $positions = [];
        foreach ($ids as $position => $id) {
            $positions[$id] = ['position' => $position];
        }

        return $positions;
    }

    private function validateComponents(int $organizationId, array $componentIds): array
    {
        $ids = array_values(array_unique($componentIds));
        $found = DigitalProduct::where('organization_id', $organizationId)->where('kind', 'file')
            ->where('is_active', true)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        if (count($ids) < 2 || $found->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'components' => 'Selecione pelo menos dois arquivos ativos desta empresa.',
            ]);
        }

        return $ids;
    }

    public function updateProduct(int $organizationId, int $productId, array $data, ?array $components): DigitalProduct
    {
        return DB::transaction(function () use ($organizationId, $productId, $data, $components) {
            $product = DigitalProduct::where('organization_id', $organizationId)
                ->lockForUpdate()->findOrFail($productId);
            if ($product->isBundle() && $components !== null) {
                $current = $product->components()->pluck('digital_products.id')->map(fn ($id) => (int) $id)->all();
                $requested = array_map('intval', array_values($components));
                $currentSet = $current;
                $requestedSet = $requested;
                sort($currentSet);
                sort($requestedSet);
                if ($currentSet !== $requestedSet) {
                    $used = DB::table('digital_order_items')->where('digital_product_id', $productId)->exists()
                        || DB::table('digital_access_grants')->where('digital_product_id', $productId)->exists();
                    if ($used) {
                        throw ValidationException::withMessages([
                            'components' => 'A composição de um combo já utilizado não pode ser alterada. Cadastre um novo combo.',
                        ]);
                    }
                    $ids = $this->validateComponents($organizationId, $requested);
                    $product->components()->sync($this->positions($ids));
                }
            }
            $product->update(Arr::only($data, ['name', 'description', 'price_cents', 'is_active']));

            return $product;
        });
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

    public function grantCourtesy(int $organizationId, int $userId, int $productId, string $email, string $reason, ?string $expiresAt, ?string $buyerName = null): DigitalAccessGrant
    {
        return DB::transaction(function () use ($organizationId, $userId, $productId, $email, $reason, $expiresAt, $buyerName) {
            $product = DigitalProduct::query()->where('organization_id', $organizationId)
                ->where('is_active', true)->lockForUpdate()->findOrFail($productId);

            return DigitalAccessGrant::create([
                'public_id' => (string) Str::uuid(),
                'organization_id' => $organizationId,
                'digital_product_id' => $product->id,
                'granted_by' => $userId,
                'buyer_email' => mb_strtolower(trim($email)),
                'source' => 'courtesy',
                'buyer_name' => $buyerName ? trim($buyerName) : null,
                'reason' => $reason,
                'expires_at' => $expiresAt,
            ]);
        });
    }
}
