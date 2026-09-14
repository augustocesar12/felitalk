<?php

return [
    'name' => env('APP_RELEASE', 'development'),
    'commit_sha' => env('APP_COMMIT_SHA', 'unknown'),
    'built_at' => env('APP_BUILT_AT'),
];
