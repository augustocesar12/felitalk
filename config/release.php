<?php

$metadataFile = base_path('release.json');
$metadata = is_file($metadataFile) ? json_decode((string) file_get_contents($metadataFile), true) : null;
$metadata = is_array($metadata) ? $metadata : [];
$sha = (string) ($metadata['commit_sha'] ?? '');
$sha = preg_match('/^[0-9a-f]{40}$/', $sha) === 1 ? $sha : null;

return [
    'name' => $sha ? substr($sha, 0, 12) : env('APP_RELEASE', 'development'),
    'commit_sha' => $sha ?? env('APP_COMMIT_SHA', 'unknown'),
    'built_at' => $sha ? ($metadata['built_at'] ?? null) : env('APP_BUILT_AT'),
];
