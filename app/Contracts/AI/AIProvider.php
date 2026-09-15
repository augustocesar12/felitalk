<?php

namespace App\Contracts\AI;

use App\Data\AI\AIRequest;
use App\Data\AI\AIResult;

interface AIProvider
{
    public function key(): string;

    public function generate(AIRequest $request): AIResult;
}
