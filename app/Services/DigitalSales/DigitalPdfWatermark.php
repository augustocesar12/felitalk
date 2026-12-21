<?php

namespace App\Services\DigitalSales;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

class DigitalPdfWatermark
{
    private function directory(): string
    {
        return storage_path('app/private/digital-watermarks');
    }

    private function limitBytes(): int
    {
        return max(64, (int) config('digital_sales.watermark_cache_mb')) * 1024 * 1024;
    }

    private function lock()
    {
        $dir = $this->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            abort(503, 'O material está temporariamente indisponível.');
        }
        $lock = fopen($dir.'/cache.lock', 'c');
        abort_unless(is_resource($lock), 503);
        @chmod($dir.'/cache.lock', 0600);
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            abort(503, 'Outro PDF está sendo preparado. Tente novamente em instantes.');
        }

        return $lock;
    }

    private function release($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function prune(): int
    {
        if (! is_dir($this->directory())) {
            return 0;
        }
        $lock = $this->lock();
        try {
            return $this->pruneLocked();
        } finally {
            $this->release($lock);
        }
    }

    private function pruneLocked(int $reserve = 0): int
    {
        $threshold = time() - max(1, (int) config('digital_sales.watermark_cache_minutes')) * 60;
        $files = [];
        $total = 0;
        $removed = 0;
        foreach (glob($this->directory().'/*.pdf') ?: [] as $file) {
            if (filemtime($file) <= $threshold) {
                if (@unlink($file)) {
                    $removed++;

                    continue;
                }
            }
            $total += filesize($file);
            $files[$file] = filemtime($file);
        }
        asort($files);
        foreach ($files as $file => $modified) {
            if ($total + $reserve <= $this->limitBytes()) {
                break;
            }
            $bytes = filesize($file);
            if (@unlink($file)) {
                $total -= $bytes;
                $removed++;
            }
        }
        // Interrupted processes may leave temporary inputs/outputs. They are never served.
        foreach (glob($this->directory().'/tmp-*') ?: [] as $file) {
            if (filemtime($file) < time() - 3600 && @unlink($file)) {
                $removed++;
            }
        }
        if ($total + $reserve > $this->limitBytes()) {
            abort(503, 'Cache de materiais temporariamente indisponível.');
        }

        return $removed;
    }

    public function download(DigitalAccessGrant $grant, DigitalProduct $product)
    {
        abort_unless((int) $grant->organization_id === (int) $product->organization_id && ! $product->isBundle(), 404);
        $order = $grant->digital_order_id ? DigitalOrder::where('organization_id', $grant->organization_id)
            ->findOrFail($grant->digital_order_id) : null;
        $identity = [
            'name' => $order?->buyer_name ?: ($grant->buyer_name ?: $grant->buyer_email),
            'date' => ($order?->paid_at ?? $grant->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y'),
            'reference' => $order ? 'Pedido '.$order->public_id : 'Cortesia '.$grant->public_id,
        ];
        $key = hash('sha256', json_encode([
            'v1', $grant->organization_id, $grant->public_id, $grant->buyer_email, $product->id,
            $product->storage_disk, $product->storage_path, $product->size_bytes,
            $product->updated_at?->getTimestamp(), $identity,
        ], JSON_THROW_ON_ERROR));
        $path = $this->directory().'/'.$key.'.pdf';
        $lock = $this->lock();
        try {
            $this->pruneLocked();
            if (! is_file($path)) {
                $this->generate($product, $identity, $path);
            }
            // A refund/revocation or session expiry during processing must still deny delivery.
            $fresh = DigitalAccessGrant::whereKey($grant->id)->firstOrFail();
            app(DigitalPortalAccess::class)->authorize(request(), $fresh);
            abort_unless($fresh->buyer_email === $grant->buyer_email, 403);
            $stream = fopen($path, 'rb');
            abort_unless(is_resource($stream), 503);
        } finally {
            $this->release($lock);
        }

        return response()->stream(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Disposition' => 'inline; filename="apostila-'.$product->id.'.pdf"',
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function generate(DigitalProduct $product, array $identity, string $path): void
    {
        $source = null;
        $output = null;
        $input = null;
        $target = null;
        try {
            $source = tempnam($this->directory(), 'tmp-source-');
            $output = tempnam($this->directory(), 'tmp-output-');
            if ($source === false || $output === false) {
                throw new \RuntimeException('Temporary file unavailable');
            }
            @chmod($source, 0600);
            @chmod($output, 0600);
            $input = Storage::disk($product->storage_disk)->readStream($product->storage_path);
            $target = fopen($source, 'wb');
            $maximum = max(1, (int) config('digital_sales.max_pdf_kilobytes')) * 1024;
            if (! is_resource($input) || ! is_resource($target)) {
                throw new \RuntimeException('PDF source unavailable');
            }
            $copied = stream_copy_to_stream($input, $target, $maximum + 1);
            fclose($target);
            $target = null;
            fclose($input);
            $input = null;
            if ($copied === false || $copied === 0 || $copied > $maximum) {
                throw new \RuntimeException('PDF size outside limit');
            }
            $process = new Process([
                (string) config('digital_sales.watermark_python'),
                base_path('scripts/digital-sales/watermark.py'), $source, $output,
            ]);
            $process->setTimeout(max(1, min(90, (int) config('digital_sales.watermark_timeout'))));
            // Recipient identity is passed via stdin, never shell arguments or logs.
            $process->setInput(json_encode($identity, JSON_THROW_ON_ERROR));
            $process->run();
            clearstatcache(true, $output);
            if (! $process->isSuccessful() || filesize($output) < 10 || filesize($output) > min($this->limitBytes(), 128 * 1024 * 1024)) {
                throw new \RuntimeException('PDF personalization failed');
            }
            $this->pruneLocked(filesize($output));
            if (! rename($output, $path)) {
                throw new \RuntimeException('PDF cache unavailable');
            }
        } catch (Throwable $exception) {
            Log::warning('Digital PDF personalization unavailable', [
                'organization_id' => $product->organization_id, 'product_id' => $product->id,
                'error_type' => $exception::class,
            ]);
            abort(503, 'Não foi possível preparar o PDF personalizado. Tente novamente ou fale com a equipe.');
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($target)) {
                fclose($target);
            }
            foreach ([$source, $output] as $temp) {
                if (is_string($temp) && is_file($temp)) {
                    @unlink($temp);
                }
            }
        }
    }
}
