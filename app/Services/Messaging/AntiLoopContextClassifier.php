<?php

namespace App\Services\Messaging;

/**
 * Advisory context only: neither menu failure nor an inbound reopen proves
 * that the remote sender is a person or a bot.
 */
final class AntiLoopContextClassifier
{
    public const REOPEN_WINDOW_SECONDS = 120;

    /**
     * @return array{classification: string, invalid_department_menu: bool, recent_inbound_reopen: bool, suggested_action: string}
     */
    public static function classify(array $conversationMetadata, array $intentPayload, int $candidateAt): array
    {
        $invalidMenu = ($conversationMetadata['awaiting_department_selection'] ?? false) === true
            && ($intentPayload['legacy_source'] ?? null) === 'department_selection'
            && ($intentPayload['event_type'] ?? null) === 'department_selection.invalid';

        // This is internal lifecycle metadata, not the body of an inbound
        // message. Only an absolute UTC timestamp can supply this signal.
        $reopenedAt = $conversationMetadata['reopened_after_close_at'] ?? null;
        $timestamp = is_string($reopenedAt)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/D', $reopenedAt)
            ? strtotime($reopenedAt)
            : false;
        $recentReopen = $timestamp !== false
            && $timestamp <= $candidateAt
            && $timestamp >= $candidateAt - self::REOPEN_WINDOW_SECONDS;

        return [
            'classification' => match (true) {
                $recentReopen => 'recent_inbound_reopen',
                $invalidMenu => 'invalid_department_menu',
                default => 'alternating_sequence',
            },
            'invalid_department_menu' => $invalidMenu,
            'recent_inbound_reopen' => $recentReopen,
            'suggested_action' => match (true) {
                $recentReopen && $invalidMenu => 'review_reopen_and_menu',
                $recentReopen => 'review_post_closure',
                $invalidMenu => 'review_human_handoff',
                default => 'review_possible_loop',
            },
        ];
    }
}
