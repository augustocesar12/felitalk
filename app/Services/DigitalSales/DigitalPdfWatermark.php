<?php

namespace App\Services\DigitalSales;

use App\Jobs\PrepareDigitalPdf;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use Illuminate\Support\Facades\Cache;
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

    private function lock(string $name = 'cache.lock', bool $wait = true)
    {
        $dir = $this->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            abort(503, 'O material está temporariamente indisponível.');
        }
        $lock = @fopen($dir.'/'.$name, 'c');
        abort_unless(is_resource($lock), 503);
        @chmod($dir.'/'.$name, 0600);
        $wouldBlock = 0;
        if (! flock($lock, LOCK_EX | ($wait ? 0 : LOCK_NB), $wouldBlock)) {
            fclose($lock);
            if (! $wouldBlock) {
                Log::error('Digital PDF lock unavailable', ['lock_type' => str_starts_with($name, 'worker-') ? 'worker' : (str_starts_with($name, 'pdf-') ? 'document' : 'metadata')]);
                abort(503, 'Não foi possível preparar o material. Tente novamente mais tarde.');
            }

            return null;
        }

        return $lock;
    }

    // Bound the number of Python processes without serializing unrelated PDFs.
    private function generationSlot()
    {
        $parallelism = max(2, min(4, (int) config('digital_sales.watermark_parallelism', 2)));
        $deadline = microtime(true) + 15;
        do {
            for ($slot = 0; $slot < $parallelism; $slot++) {
                $lock = $this->lock('worker-'.$slot.'.lock', false);
                if (is_resource($lock)) {
                    return $lock;
                }
            }
            usleep(100000);
        } while (microtime(true) < $deadline);

        Log::warning('Digital PDF workers saturated');
        abort(503, 'Os materiais estão sendo preparados. Tente novamente em instantes.', ['Retry-After' => '15']);
    }

    private function release($lock): void
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function prune(): int
    {
        if (! is_dir($this->directory())) {
            return 0;
        }
        $lock = $this->lock();
        abort_unless(is_resource($lock), 503);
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

    private function identityAndKey(DigitalAccessGrant $grant, DigitalProduct $product): array
    {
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

        return [$identity, $key];
    }

    /**
     * Run only in the dedicated CLI worker. The worker checks access again.
     */
    public function prepare(DigitalAccessGrant $grant, DigitalProduct $product): void
    {
        [$identity, $key] = $this->identityAndKey($grant, $product);
        $path = $this->directory().'/'.$key.'.pdf';
        $lock = $this->lock('pdf-'.substr($key, 0, 3).'.lock');
        abort_unless(is_resource($lock), 503);
        try {
            $metadata = $this->lock();
            abort_unless(is_resource($metadata), 503);
            try {
                clearstatcache(true, $path);
                $threshold = time() - max(1, (int) config('digital_sales.watermark_cache_minutes')) * 60;
                if (is_file($path) && filemtime($path) > $threshold) {
                    return;
                }
            } finally {
                $this->release($metadata);
            }

            $slot = $this->generationSlot();
            try {
                $stream = $this->generate($product, $identity, $path);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            } finally {
                $this->release($slot);
            }
        } finally {
            $this->release($lock);
        }
    }

    public function download(DigitalAccessGrant $grant, DigitalProduct $product)
    {
        abort_unless((int) $grant->organization_id === (int) $product->organization_id && ! $product->isBundle(), 404);
        [$identity, $key] = $this->identityAndKey($grant, $product);
        $path = $this->directory().'/'.$key.'.pdf';
        // Stable striped locks avoid unbounded lock files. Only matching stripes wait
        // for generation; metadata locking is held for open/publish/prune only.
        $lock = $this->lock('pdf-'.substr($key, 0, 3).'.lock', ! config('digital_sales.watermark_async'));
        if (! is_resource($lock) && config('digital_sales.watermark_async')) {
            return response()->view('digital-portal.preparing', [], 202, [
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
                'Retry-After' => '8',
            ]);
        }
        abort_unless(is_resource($lock), 503);
        $stream = null;
        try {
            $metadata = $this->lock();
            abort_unless(is_resource($metadata), 503);
            try {
                clearstatcache(true, $path);
                $threshold = time() - max(1, (int) config('digital_sales.watermark_cache_minutes')) * 60;
                if (is_file($path) && filemtime($path) > $threshold) {
                    $stream = @fopen($path, 'rb');
                }
            } finally {
                $this->release($metadata);
            }

            if (! is_resource($stream) && config('digital_sales.watermark_async')) {
                // A synchronous queue would run the job in PHP-FPM and defeat isolation.
                abort_if(config('queue.default') === 'sync', 503, 'A preparação de materiais está temporariamente indisponível.');
                $job = new PrepareDigitalPdf((int) $grant->organization_id, (int) $grant->id, (int) $product->id);
                if (Cache::has($job->statusKey())) {
                    return response()->view('digital-portal.preparation-failed', [], 503, [
                        'Cache-Control' => 'private, no-store',
                        'Referrer-Policy' => 'no-referrer',
                        'Retry-After' => '600',
                    ]);
                }
                PrepareDigitalPdf::dispatch((int) $grant->organization_id, (int) $grant->id, (int) $product->id)
                    ->onQueue((string) config('digital_sales.watermark_queue', 'digital-pdf'));

                return response()->view('digital-portal.preparing', [], 202, [
                    'Cache-Control' => 'private, no-store',
                    'Referrer-Policy' => 'no-referrer',
                    'Retry-After' => '8',
                ]);
            }

            if (! is_resource($stream)) {
                $slot = $this->generationSlot();
                try {
                    $stream = $this->generate($product, $identity, $path);
                } finally {
                    $this->release($slot);
                }
            }

            // Revocation, refund and expired sessions still deny even cached or partial delivery.
            $fresh = DigitalAccessGrant::whereKey($grant->id)->firstOrFail();
            app(DigitalPortalAccess::class)->authorize(request(), $fresh);
            abort_unless($fresh->buyer_email === $grant->buyer_email, 403);

            return $this->streamPdf($stream, $product);
        } catch (Throwable $exception) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            throw $exception;
        } finally {
            $this->release($lock);
        }
    }

    private function streamPdf($stream, DigitalProduct $product)
    {
        $size = fstat($stream)['size'];
        abort_unless($size > 0, 503);
        $headers = [
            'Content-Disposition' => 'inline; filename="apostila-'.$product->id.'.pdf"',
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
        ];
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = request()->header('Range');
        // No strong validator on a private response: If-Range falls back to the full representation.
        if ($range !== null && ! request()->headers->has('If-Range')) {
            $valid = preg_match('/^bytes=(\d*)-(\d*)$/D', trim($range), $matches) === 1
                && ($matches[1] !== '' || $matches[2] !== '');
            if ($valid && $matches[1] === '') {
                $suffix = (int) $matches[2];
                $valid = $suffix > 0;
                $start = max(0, $size - $suffix);
            } elseif ($valid) {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min($end, (int) $matches[2]);
                }
                $valid = $start < $size && $start <= $end;
            }
            if (! $valid) {
                fclose($stream);

                return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
            $status = 206;
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }
        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;

        return response()->stream(function () use ($stream, $start, $length) {
            try {
                if (fseek($stream, $start) !== 0) {
                    return;
                }
                $remaining = $length;
                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }

    private function generate(DigitalProduct $product, array $identity, string $path)
    {
        $stage = 'temporary_files';
        $process = null;
        $pythonFailure = null;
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
            $stage = 'r2_read';
            $input = Storage::disk($product->storage_disk)->readStream($product->storage_path);
            $target = fopen($source, 'wb');
            $maximum = max(1, (int) config('digital_sales.max_pdf_kilobytes')) * 1024;
            if (! is_resource($input) || ! is_resource($target)) {
                throw new \RuntimeException('PDF source unavailable');
            }
            $stage = 'source_copy';
            $copied = stream_copy_to_stream($input, $target, $maximum + 1);
            fclose($target);
            $target = null;
            fclose($input);
            $input = null;
            if ($copied === false || $copied === 0 || $copied > $maximum) {
                throw new \RuntimeException('PDF size outside limit');
            }
            $stage = 'python';
            $process = new Process([
                (string) config('digital_sales.watermark_python'),
                base_path('scripts/digital-sales/watermark.py'), $source, $output,
            ]);
            $process->setTimeout(max(1, min(90, (int) config('digital_sales.watermark_timeout'))));
            // Recipient identity is passed via stdin, never shell arguments or logs.
            $process->setInput(json_encode($identity, JSON_THROW_ON_ERROR));
            $process->run();
            if (! $process->isSuccessful()) {
                $marker = trim($process->getErrorOutput());
                $pythonFailure = in_array($marker, ['PDF_ERROR:DEPENDENCY', 'PDF_ERROR:UNSUPPORTED',
                    'PDF_ERROR:MEMORY', 'PDF_ERROR:IO', 'PDF_ERROR:PROCESSING'], true) ? $marker : 'unknown';
            }
            clearstatcache(true, $output);
            if (! $process->isSuccessful() || filesize($output) < 10 || filesize($output) > min($this->limitBytes(), 128 * 1024 * 1024)) {
                throw new \RuntimeException('PDF personalization failed');
            }
            $stage = 'cache_publish';
            $metadata = $this->lock();
            if (! is_resource($metadata)) {
                throw new \RuntimeException('PDF cache lock unavailable');
            }
            try {
                $this->pruneLocked(filesize($output));
                if (! rename($output, $path)) {
                    throw new \RuntimeException('PDF cache unavailable');
                }
                // Open before releasing the metadata lock; Linux retains the inode
                // even if another worker subsequently evicts the cache entry.
                $stream = @fopen($path, 'rb');
                if (! is_resource($stream)) {
                    throw new \RuntimeException('PDF cache open failed');
                }

                return $stream;
            } finally {
                $this->release($metadata);
            }
        } catch (Throwable $exception) {
            Log::warning('Digital PDF personalization unavailable', [
                'organization_id' => $product->organization_id, 'product_id' => $product->id,
                'stage' => $stage, 'error_type' => $exception::class,
                'python_exit_code' => $process?->getExitCode(), 'python_failure' => $pythonFailure,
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
