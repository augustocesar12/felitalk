<?php

namespace Tests\Unit;

use App\Services\Messaging\AntiLoopSequenceDetector;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AntiLoopSequenceDetectorTest extends TestCase
{
    public function test_flags_fourth_candidate_after_three_alternating_pairs(): void
    {
        $this->assertTrue((new AntiLoopSequenceDetector)->wouldFlag($this->sequence(), 108));
    }

    public function test_does_not_flag_without_pending_inbound(): void
    {
        $this->assertFalse((new AntiLoopSequenceDetector)->wouldFlag(array_slice($this->sequence(), 0, 6), 108));
    }

    public function test_does_not_flag_when_threshold_is_not_reached(): void
    {
        $this->assertFalse((new AntiLoopSequenceDetector)->wouldFlag($this->sequence(), 108, 60, 4));
    }

    public function test_excludes_events_outside_window(): void
    {
        $this->assertFalse((new AntiLoopSequenceDetector)->wouldFlag($this->sequence(), 108, 5));
    }

    public function test_inclusive_window_boundary(): void
    {
        $this->assertTrue((new AntiLoopSequenceDetector)->wouldFlag($this->sequence(), 108, 8));
    }

    public function test_non_automatic_outbound_resets_sequence(): void
    {
        $events = $this->sequence();
        $events[3]['kind'] = 'reset';

        $this->assertFalse((new AntiLoopSequenceDetector)->wouldFlag($events, 108));
    }

    public function test_inbound_burst_resets_sequence(): void
    {
        $events = $this->sequence();
        $events[3]['kind'] = 'inbound';

        $this->assertFalse((new AntiLoopSequenceDetector)->wouldFlag($events, 108));
    }

    public function test_rejects_future_events(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AntiLoopSequenceDetector)->wouldFlag($this->sequence(), 105);
    }

    public function test_rejects_out_of_order_events(): void
    {
        $events = $this->sequence();
        $events[3]['occurred_at'] = 100;

        $this->expectException(InvalidArgumentException::class);

        (new AntiLoopSequenceDetector)->wouldFlag($events, 108);
    }

    public function test_rejects_invalid_threshold(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AntiLoopSequenceDetector)->wouldFlag($this->sequence(), 108, 60, 0);
    }

    private function sequence(): array
    {
        return [
            ['kind' => 'inbound', 'occurred_at' => 100],
            ['kind' => 'automatic_reply', 'occurred_at' => 101],
            ['kind' => 'inbound', 'occurred_at' => 102],
            ['kind' => 'automatic_reply', 'occurred_at' => 103],
            ['kind' => 'inbound', 'occurred_at' => 104],
            ['kind' => 'automatic_reply', 'occurred_at' => 105],
            ['kind' => 'inbound', 'occurred_at' => 106],
        ];
    }
}
