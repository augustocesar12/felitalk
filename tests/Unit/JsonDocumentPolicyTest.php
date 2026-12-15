<?php

namespace Tests\Unit;

use App\Services\WhatsApp\FiscalDocumentPolicy;
use PHPUnit\Framework\TestCase;

class JsonDocumentPolicyTest extends TestCase
{
    public function test_json_validation_and_download_policy(): void
    {
        $this->assertTrue(FiscalDocumentPolicy::valid('json', '{"nome":"teste","itens":[1,2]}'));
        $this->assertTrue(FiscalDocumentPolicy::valid('json', '[]'));
        $this->assertFalse(FiscalDocumentPolicy::valid('json', '{"nome":'));
        $this->assertFalse(FiscalDocumentPolicy::valid('json', '<NFe/>'));
        $this->assertFalse(FiscalDocumentPolicy::valid('json', '{"chave":"-----BEGIN PRIVATE KEY----- fixture"}'));
        $this->assertFalse(FiscalDocumentPolicy::valid('json', str_repeat('[', 150).'0'.str_repeat(']', 150)));
        $this->assertTrue(FiscalDocumentPolicy::acceptedMime('json', 'application/json'));
        $this->assertTrue(FiscalDocumentPolicy::acceptedMime('json', 'text/plain'));
        $this->assertFalse(FiscalDocumentPolicy::acceptedMime('json', 'image/png'));
        $this->assertTrue(FiscalDocumentPolicy::requiresDownload('application/json', 'dados.json'));
        $this->assertTrue(FiscalDocumentPolicy::requiresDownload('application/octet-stream', 'dados.JSON'));
        $this->assertSame('json', FiscalDocumentPolicy::mimeExtension('application/json; charset=UTF-8'));
        $this->assertTrue(FiscalDocumentPolicy::validXml('<NFe/>'));
        $this->assertFalse(FiscalDocumentPolicy::validXml('<NFe>'));
    }
}
