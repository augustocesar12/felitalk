<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantHistoryParser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AssistantHistoryParserTest extends TestCase
{
    public function test_android_and_ios_export_formats_keep_original_author_date_and_media(): void
    {
        $parser = new AssistantHistoryParser;
        $rows = $parser->parse("17/12/2026 09:15 - João: duas pizzas\nmais uma\n[17/12/2026, 09:16:42] Ana: <anexado: comprovante.pdf>\n17/12/26 09:17 - João: PTT-123.opus (arquivo anexado)", 'America/Sao_Paulo');
        $this->assertCount(3, $rows);
        $this->assertSame("duas pizzas\nmais uma", $rows[0]['body']);
        $this->assertSame('João', $rows[0]['sender']);
        $this->assertSame('2026-12-17T09:16:42-03:00', $rows[1]['at']->format('c'));
        $this->assertSame('comprovante.pdf', $rows[1]['attachment']);
        $this->assertSame('PTT-123.opus', $rows[2]['attachment']);
    }

    public function test_identical_messages_in_same_minute_have_distinct_stable_keys(): void
    {
        $parser = new AssistantHistoryParser;
        $text = "17/12/2026 09:15 - João: ok\n17/12/2026 09:15 - João: ok";
        $rows = $parser->parse($text, 'America/Sao_Paulo');
        $this->assertNotSame($rows[0]['key'], $rows[1]['key']);
        $this->assertSame($rows[1]['key'], $parser->parse($text, 'America/Sao_Paulo')[1]['key']);
    }

    public function test_invalid_dates_are_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        (new AssistantHistoryParser)->parse('31/02/2026 09:15 - João: ok', 'America/Sao_Paulo');
    }
}
