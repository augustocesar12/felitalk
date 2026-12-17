<?php

namespace App\Services\Scheduling;

/** AI only proposes IDs. All names and selections come from the current tenant catalog. */
final class GuidedCatalogSuggestions
{
    public static function enabled(array $settings): bool
    {
        return data_get($settings, 'services_automation.ai_catalog_enabled') === true;
    }

    public static function context(array $catalog): array
    {
        $items = [];
        foreach ($catalog as $service) {
            if (! is_array($service) || ! isset($service['id'], $service['name'])
                || (! is_int($service['id']) && ! is_string($service['id']))
                || ! is_string($service['name']) || trim($service['name']) === '') {
                continue;
            }
            $id = (string) $service['id'];
            if ($id === '' || strlen($id) > 100) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'name' => mb_substr($service['name'], 0, 250),
                'description' => is_string($service['description'] ?? null) ? mb_substr($service['description'], 0, 500) : null,
            ];
        }

        // Do not let a partial catalog produce falsely confident matches.
        return count($items) <= 150 ? $items : [];
    }

    public static function resolve(array $catalog, mixed $ids, int $max = 5): array
    {
        if (! is_array($ids) || $ids === [] || count($ids) > $max) {
            return [];
        }
        $byId = [];
        foreach (self::context($catalog) as $item) {
            $byId[$item['id']][] = $item;
        }
        $resolved = [];
        foreach ($ids as $id) {
            if (! is_string($id) || isset($resolved[$id]) || count($byId[$id] ?? []) !== 1) {
                return [];
            }
            $item = $byId[$id][0];
            $resolved[$id] = ['id' => $item['id'], 'name' => $item['name']];
        }

        return array_values($resolved);
    }

    public static function rules(): array
    {
        return [
            'interpretation.entities.catalog_service_ids' => ['nullable', 'array', 'max:5'],
            'interpretation.entities.catalog_service_ids.*' => ['required', 'string', 'max:100', 'distinct'],
        ];
    }
}
