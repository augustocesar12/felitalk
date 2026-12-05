<?php

namespace App\Services\WhatsApp;

use DOMDocument;

final class FiscalDocumentPolicy
{
    public const XML = 'application/xml';

    public const TEXT = 'text/plain';

    public static function isXml(string $mime): bool
    {
        return in_array(strtolower(trim(explode(';', $mime, 2)[0])), [self::XML, 'text/xml'], true);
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
        return self::isXml($mime)
            || in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['xml', 'txt'], true);
    }
}
