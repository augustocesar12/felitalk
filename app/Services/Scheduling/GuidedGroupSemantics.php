<?php

namespace App\Services\Scheduling;

use Illuminate\Support\Str;

final class GuidedGroupSemantics
{
    /** The V1 envelope is unchanged; the optional group extension is independently versioned. */
    public static function rules(): array
    {
        $prefix = 'interpretation.group_semantics';

        return [
            $prefix => ['nullable', 'array:schema_version,requests,same_day,time_relationship'],
            $prefix.'.schema_version' => ['required_with:'.$prefix, 'integer', 'in:2'],
            $prefix.'.requests' => ['required_with:'.$prefix, 'array', 'min:1', 'max:6'],
            $prefix.'.requests.*' => ['required', 'array:beneficiary_query,service_queries,professional_query,date_expression,period'],
            $prefix.'.requests.*.beneficiary_query' => ['required', 'string', 'max:100'],
            $prefix.'.requests.*.service_queries' => ['required', 'array', 'min:1', 'max:5'],
            $prefix.'.requests.*.service_queries.*' => ['required', 'string', 'max:100'],
            $prefix.'.requests.*.professional_query' => ['nullable', 'string', 'max:100'],
            $prefix.'.requests.*.date_expression' => ['nullable', 'string', 'max:100'],
            $prefix.'.requests.*.period' => ['nullable', 'in:morning,afternoon,evening'],
            $prefix.'.same_day' => ['nullable', 'boolean'],
            $prefix.'.time_relationship' => ['nullable', 'in:simultaneous,consecutive,independent'],
        ];
    }

    /**
     * Check literal evidence in the persisted inbound message. This is not
     * identity verification, and it does not establish service assignment.
     */
    public function supported(array $proposal, string $message): bool
    {
        $requests = $proposal['requests'] ?? [];
        if (! array_is_list($requests) || count($requests) < 1 || count($requests) > 6
            || (int) ($proposal['schema_version'] ?? 0) !== 2) {
            return false;
        }
        if (count($requests) === 1 && count($requests[0]['service_queries'] ?? []) < 2) {
            return false;
        }
        $text = $this->normalize($message);
        $beneficiaries = [];
        foreach ($requests as $request) {
            $beneficiary = $this->normalize((string) ($request['beneficiary_query'] ?? ''));
            if (! $this->contains($text, $beneficiary) || isset($beneficiaries[$beneficiary])) {
                return false;
            }
            $beneficiaries[$beneficiary] = true;
            foreach ($request['service_queries'] ?? [] as $query) {
                if (! $this->contains($text, $this->normalize($query))) {
                    return false;
                }
            }
            foreach (['professional_query', 'date_expression'] as $field) {
                if (filled($request[$field] ?? null) && ! $this->contains($text, $this->normalize($request[$field]))) {
                    return false;
                }
            }
        }

        return true;
    }

    private function contains(string $message, string $query): bool
    {
        return $query !== '' && (bool) preg_match('/(?<![a-z0-9])'.preg_quote($query, '/').'(?![a-z0-9])/u', $message);
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', Str::ascii(Str::lower($value))));
    }
}
