<?php

namespace Tests\Unit;

use App\Services\Messaging\AntiLoopContextClassifier;
use PHPUnit\Framework\TestCase;

class AntiLoopContextClassifierTest extends TestCase
{
    public function test_unclassified_alternation_does_not_prove_a_bot(): void
    {
        $context = AntiLoopContextClassifier::classify([], [], 200);

        $this->assertSame('alternating_sequence', $context['classification']);
        $this->assertFalse($context['invalid_department_menu']);
        $this->assertFalse($context['recent_inbound_reopen']);
        $this->assertSame('review_possible_loop', $context['suggested_action']);
    }

    public function test_invalid_menu_requires_both_active_menu_and_internal_intent(): void
    {
        $metadata = ['awaiting_department_selection' => true];
        $intent = ['legacy_source' => 'department_selection', 'event_type' => 'department_selection.invalid'];
        $context = AntiLoopContextClassifier::classify($metadata, $intent, 200);

        $this->assertSame('invalid_department_menu', $context['classification']);
        $this->assertSame('review_human_handoff', $context['suggested_action']);
        $this->assertFalse(AntiLoopContextClassifier::classify([], $intent, 200)['invalid_department_menu']);
        $this->assertFalse(AntiLoopContextClassifier::classify($metadata, ['event_type' => 'department_selection.invalid'], 200)['invalid_department_menu']);
    }

    public function test_recent_reopen_keeps_both_signals_and_expires(): void
    {
        $metadata = [
            'awaiting_department_selection' => true,
            'reopened_after_close_at' => '1970-01-01T00:01:40.000000Z',
        ];
        $intent = ['legacy_source' => 'department_selection', 'event_type' => 'department_selection.invalid'];
        $context = AntiLoopContextClassifier::classify($metadata, $intent, 220);

        $this->assertSame('recent_inbound_reopen', $context['classification']);
        $this->assertTrue($context['invalid_department_menu']);
        $this->assertTrue($context['recent_inbound_reopen']);
        $this->assertSame('review_reopen_and_menu', $context['suggested_action']);
        $this->assertFalse(AntiLoopContextClassifier::classify($metadata, $intent, 221)['recent_inbound_reopen']);
        $this->assertFalse(AntiLoopContextClassifier::classify($metadata, $intent, 99)['recent_inbound_reopen']);
    }

    public function test_malformed_or_relative_timestamps_are_not_evidence(): void
    {
        foreach (['now', 'yesterday', [], null, 'invalid'] as $timestamp) {
            $context = AntiLoopContextClassifier::classify(['reopened_after_close_at' => $timestamp], [], 200);

            $this->assertFalse($context['recent_inbound_reopen']);
        }
    }
}
