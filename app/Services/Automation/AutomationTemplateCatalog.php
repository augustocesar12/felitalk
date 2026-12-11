<?php

namespace App\Services\Automation;

use RuntimeException;

/** Metadata-only registry. Publication and execution are deliberately separate. */
final class AutomationTemplateCatalog
{
    public function profiles(?string $niche = null): array
    {
        $manifest = json_decode((string) file_get_contents(base_path('resources/automation/catalog.json')), true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['schema_version'] ?? null) !== 1 || ! is_array($manifest['profiles'] ?? null)) {
            throw new RuntimeException('Invalid automation catalog.');
        }

        $seen = [];
        $profiles = [];
        foreach ($manifest['profiles'] as $profile) {
            $slug = $profile['slug'] ?? '';
            $version = $profile['version'] ?? '';
            $key = $slug.':'.$version;
            if (! is_string($slug) || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $slug) !== 1
                || ! is_string($version) || preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1
                || isset($seen[$key]) || ($profile['status'] ?? null) !== 'draft'
                || ($profile['artifact'] ?? null) !== null
                || ! is_string($profile['title'] ?? null)
                || ! is_array($profile['niches'] ?? null)
                || ! is_array($profile['required_entitlements'] ?? null)
                || ! is_array($profile['optional_entitlements'] ?? null)
                || ! is_array($profile['events'] ?? null)
                || ! is_array($profile['parameters'] ?? null)) {
                throw new RuntimeException('Invalid or executable automation template metadata.');
            }
            $seen[$key] = true;
            if ($niche !== null && ! in_array($niche, $profile['niches'], true)) {
                continue;
            }

            // Expose only reviewed metadata; never arbitrary manifest fields.
            $profiles[] = array_intersect_key($profile, array_flip(['slug', 'title', 'version', 'status', 'niches',
                'required_entitlements', 'optional_entitlements', 'events', 'engine', 'parameters', 'release_notes']));
        }

        return $profiles;
    }
}
