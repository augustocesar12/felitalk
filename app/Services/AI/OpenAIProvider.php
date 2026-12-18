<?php

namespace App\Services\AI;

use App\Contracts\AI\AIProvider;
use App\Data\AI\AIRequest;
use App\Data\AI\AIResult;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class OpenAIProvider implements AIProvider
{
    public function key(): string
    {
        return 'openai';
    }

    public function generate(AIRequest $request): AIResult
    {
        $apiKey = (string) config('services.openai.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('AI provider is not configured.');
        }
        $model = $request->model ?: (string) config('services.openai.model', 'gpt-5-nano');
        $properties = collect($request->schema)->map(fn ($type) => ['type' => $type])->all();
        $response = Http::baseUrl((string) config('services.openai.base_url'))->withToken($apiKey)->acceptJson()
            ->connectTimeout(5)->timeout((int) config('services.openai.timeout', 20))->post('responses', [
                'model' => $model,
                'input' => [['role' => 'system', 'content' => $request->systemPrompt], ['role' => 'user', 'content' => $request->input]],
                'text' => ['format' => ['type' => 'json_schema', 'name' => $request->feature, 'strict' => true,
                    'schema' => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false]]],
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('AI provider HTTP '.$response->status().'.');
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('AI provider returned invalid JSON.');
        }
        $text = is_string($json['output_text'] ?? null) ? $json['output_text'] : '';
        if ($text === '') {
            foreach ($json['output'] ?? [] as $item) {
                if (($item['type'] ?? null) !== 'message') {
                    continue;
                }
                foreach ($item['content'] ?? [] as $content) {
                    if (($content['type'] ?? null) === 'output_text' && is_string($content['text'] ?? null)) {
                        $text .= $content['text'];
                    }
                }
            }
        }
        $output = json_decode($text, true);
        if (! is_array($output)) {
            throw new RuntimeException('AI provider returned an invalid structured output.');
        }

        return new AIResult($output, 'openai', (string) ($json['model'] ?? $model), (int) data_get($json, 'usage.input_tokens', 0), (int) data_get($json, 'usage.output_tokens', 0), $json['id'] ?? null);
    }
}
