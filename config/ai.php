<?php

return [
    'default_provider' => env('AI_DEFAULT_PROVIDER', 'openai'),
    'pricing_per_million' => [
        'gpt-6-luna' => ['input' => 0.10, 'output' => 0.50],
        'gpt-5' => ['input' => 1.25, 'output' => 10.00],
        'gpt-5-mini' => ['input' => 0.25, 'output' => 2.00],
        'gpt-5-nano' => ['input' => 0.05, 'output' => 0.40],
        'gpt-4.1-mini' => ['input' => 0.40, 'output' => 1.60],
    ],
];
