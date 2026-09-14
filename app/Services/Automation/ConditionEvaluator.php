<?php

namespace App\Services\Automation;

use InvalidArgumentException;

final class ConditionEvaluator
{
    public const OPERATORS = [
        'equals', 'not_equals', 'contains', 'not_contains', 'in', 'not_in',
        'exists', 'greater_than', 'less_than',
    ];

    public const FIELDS = [
        'event.type', 'conversation.status', 'conversation.canonical_status', 'conversation.priority',
        'conversation.channel', 'conversation.department_id', 'conversation.agent_id',
        'contact.id', 'contact.name', 'contact.type', 'opportunity.status', 'opportunity.stage_id',
    ];

    /** @param list<array{field: string, operator: string, value?: mixed}> $conditions */
    public function evaluate(array $conditions, array $facts): bool
    {
        foreach ($conditions as $condition) {
            $field = (string) ($condition['field'] ?? '');
            $operator = (string) ($condition['operator'] ?? '');

            if (! in_array($field, self::FIELDS, true) || ! in_array($operator, self::OPERATORS, true)) {
                throw new InvalidArgumentException('Rule condition uses a field or operator outside the allowlist.');
            }

            $actual = data_get($facts, $field);
            $expected = $condition['value'] ?? null;
            $matched = match ($operator) {
                'equals' => $actual == $expected,
                'not_equals' => $actual != $expected,
                'contains' => str_contains(mb_strtolower((string) $actual), mb_strtolower((string) $expected)),
                'not_contains' => ! str_contains(mb_strtolower((string) $actual), mb_strtolower((string) $expected)),
                'in' => is_array($expected) && in_array($actual, $expected, true),
                'not_in' => is_array($expected) && ! in_array($actual, $expected, true),
                'exists' => (bool) $expected === ($actual !== null),
                'greater_than' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
                'less_than' => is_numeric($actual) && is_numeric($expected) && $actual < $expected,
            };

            if (! $matched) {
                return false;
            }
        }

        return true;
    }
}
