<?php

namespace App\Services\WhatsApp;

use DOMDocument;
use RarArchive;
use RarEntry;
use Throwable;
use ZipArchive;

final class FiscalDocumentPolicy
{
    public const XML = 'application/xml';

    public const TEXT = 'text/plain';

    public const JSON = 'application/json';

    public const EXTENDED = [
        'xml' => self::XML,
        'json' => self::JSON,
        'csv' => 'text/csv',
        'cer' => 'application/pkix-cert',
        'zip' => 'application/zip',
        'rar' => 'application/vnd.rar',
    ];

    public static function mimeExtension(string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));

        return match ($mime) {
            self::XML, 'text/xml' => 'xml',
            self::JSON, 'text/json' => 'json',
            'text/csv', 'application/csv', 'text/x-csv' => 'csv',
            'application/pkix-cert', 'application/x-x509-ca-cert', 'application/x-x509-user-cert' => 'cer',
            'application/zip', 'application/x-zip-compressed' => 'zip',
            'application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed' => 'rar',
            default => null,
        };
    }

    public static function available(string $extension): bool
    {
        return match ($extension) {
            'zip' => class_exists(ZipArchive::class),
            'rar' => class_exists(RarArchive::class) && class_exists(RarEntry::class),
            'cer' => function_exists('openssl_x509_read'),
            default => true,
        };
    }

    public static function acceptedMime(string $extension, string $mime): bool
    {
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));

        return match ($extension) {
            'xml' => in_array($mime, [self::XML, 'text/xml', self::TEXT, 'application/octet-stream'], true),
            'json' => in_array($mime, [self::JSON, 'text/json', self::TEXT, 'application/octet-stream'], true),
            'txt' => $mime === self::TEXT,
            'csv' => in_array($mime, [self::TEXT, 'text/csv', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel'], true),
            'cer' => in_array($mime, ['application/pkix-cert', 'application/x-x509-ca-cert', 'application/x-x509-user-cert', self::TEXT, 'application/octet-stream'], true),
            'zip' => in_array($mime, ['application/zip', 'application/x-zip-compressed'], true),
            'rar' => in_array($mime, ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'], true),
            default => false,
        };
    }

    public static function valid(string $extension, string $bytes): bool
    {
        if (! self::available($extension)) {
            return false;
        }

        return match ($extension) {
            'xml' => self::validXml($bytes),
            'json' => self::validText($bytes) && json_validate($bytes, 128),
            'txt', 'csv' => self::validText($bytes),
            'cer' => self::validPublicCertificate($bytes),
            'zip', 'rar' => self::validArchive($extension, $bytes),
            default => false,
        };
    }

    private static function validPublicCertificate(string $bytes): bool
    {
        if (strlen($bytes) > 65536 || $bytes === '') {
            return false;
        }
        if (str_contains($bytes, '-----BEGIN')) {
            if (preg_match('/\A-----BEGIN CERTIFICATE-----\s+([A-Za-z0-9+\/=\r\n]+)\s*-----END CERTIFICATE-----\s*\z/', trim($bytes), $matches) !== 1) {
                return false;
            }
            $der = base64_decode(preg_replace('/\s+/', '', $matches[1]), true);
        } else {
            $der = $bytes;
        }
        if (! is_string($der) || $der === '') {
            return false;
        }
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
        $certificate = @openssl_x509_read($pem);
        if ($certificate === false || ! openssl_x509_export($certificate, $exported)) {
            return false;
        }
        $roundTrip = preg_replace('/-----[^-]+-----|\s+/', '', $exported);

        return base64_decode($roundTrip, true) === $der;
    }

    private static function validArchive(string $extension, string $bytes): bool
    {
        if ($extension === 'zip' && ! str_starts_with($bytes, "PK\x03\x04")) {
            return false;
        }
        if ($extension === 'rar' && ! str_starts_with($bytes, "Rar!\x1a\x07\x00")
            && ! str_starts_with($bytes, "Rar!\x1a\x07\x01\x00")) {
            return false;
        }
        $path = tempnam(sys_get_temp_dir(), 'felitalk-archive-');
        if ($path === false) {
            return false;
        }

        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                return false;
            }

            return $extension === 'zip' ? self::inspectZip($path) : self::inspectRar($path);
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($path);
        }
    }

    private static function inspectZip(string $path): bool
    {
        $zip = new ZipArchive;
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            return false;
        }
        try {
            if ($zip->numFiles < 1 || $zip->numFiles > 200) {
                return false;
            }
            $total = 0;
            $files = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if (! is_array($entry) || ($entry['encryption_method'] ?? -1) !== ZipArchive::EM_NONE
                    || ! $zip->getExternalAttributesIndex($i, $host, $attributes)) {
                    return false;
                }
                $directory = str_ends_with($entry['name'], '/');
                if ($host === ZipArchive::OPSYS_UNIX && ! in_array(($attributes >> 16) & 0170000, [0, 0040000, 0100000], true)) {
                    return false;
                }
                if (! self::safeArchiveEntry($entry['name'], $directory, (int) $entry['size'], $total)) {
                    return false;
                }
                $files += $directory ? 0 : 1;
            }

            return $files > 0;
        } finally {
            $zip->close();
        }
    }

    private static function inspectRar(string $path): bool
    {
        $rar = @RarArchive::open($path);
        if ($rar === false) {
            return false;
        }
        try {
            $entries = $rar->getEntries();
            if ($rar->isBroken() || ! is_array($entries) || count($entries) < 1 || count($entries) > 200) {
                return false;
            }
            $total = 0;
            $files = 0;
            foreach ($entries as $entry) {
                if ($entry->isEncrypted()
                    || ($entry->getHostOs() === RarEntry::HOST_UNIX && ! in_array($entry->getAttr() & 0170000, [0040000, 0100000], true))
                    || ! self::safeArchiveEntry($entry->getName(), $entry->isDirectory(), $entry->getUnpackedSize(), $total)) {
                    return false;
                }
                $files += $entry->isDirectory() ? 0 : 1;
            }

            return $files > 0;
        } finally {
            $rar->close();
        }
    }

    private static function safeArchiveEntry(string $name, bool $directory, int $size, int &$total): bool
    {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, ':')
            || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0
            || in_array('..', explode('/', $name), true)
            || $size < 0 || $size > 20 * 1024 * 1024) {
            return false;
        }
        $total += $size;
        if ($total > 100 * 1024 * 1024) {
            return false;
        }

        return $directory || in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'xml', 'txt', 'csv', 'cer', 'jpg', 'jpeg', 'png', 'webp'], true);
    }

    public static function isXml(string $mime): bool
    {
        return in_array(strtolower(trim(explode(';', $mime, 2)[0])), [self::XML, 'text/xml'], true);
    }

    public static function isJson(string $mime): bool
    {
        return in_array(strtolower(trim(explode(';', $mime, 2)[0])), [self::JSON, 'text/json'], true);
    }

    public static function isPrivateKeyFormat(string $extension, string $mime): bool
    {
        return in_array(strtolower($extension), ['pfx', 'p12', 'key', 'pem', 'p8'], true)
            || in_array(strtolower(trim(explode(';', $mime, 2)[0])), ['application/x-pkcs12', 'application/pkcs12', 'application/x-pem-file', 'application/pkcs8'], true);
    }

    public static function validXml(string $bytes): bool
    {
        // Fiscal XML is UTF-8. Do not load DTDs, substitute entities or resolve external resources.
        if ($bytes === '' || preg_match('//u', $bytes) !== 1 || str_contains($bytes, "\0") || stripos($bytes, '<!DOCTYPE') !== false) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;

            return $document->loadXML($bytes, LIBXML_NONET)
                && $document->doctype === null
                && $document->documentElement !== null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function validText(string $bytes): bool
    {
        return $bytes !== ''
            && preg_match('//u', $bytes) === 1
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes) === 0
            && preg_match('/-----BEGIN [^-]*(?:PRIVATE KEY|PKCS12)[^-]*-----/i', $bytes) === 0;
    }

    public static function requiresDownload(string $mime, string $filename): bool
    {
        return self::isXml($mime) || self::isJson($mime)
            || in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['xml', 'json', 'txt', 'csv', 'cer', 'zip', 'rar'], true);
    }
}
