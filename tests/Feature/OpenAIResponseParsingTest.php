<?php

namespace Tests\Feature;

use App\Data\AI\AIRequest;
use App\Services\AI\OpenAIProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OpenAIResponseParsingTest extends TestCase
{
    public function test_reads_message_after_reasoning_and_honors_requested_model(): void
    {
        config(['services.openai.api_key' => 'test-key', 'services.openai.base_url' => 'https://example.test/v1']);
        Http::fake([
            '*' => Http::response([
                'model' => 'gpt-6-luna',
                'output' => [
                    ['type' => 'reasoning', 'summary' => []],
                    ['type' => 'message', 'content' => [
                        ['type' => 'output_text', 'text' => '{"confidence":0.99}'],
                    ]],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
        ]);

        $result = (new OpenAIProvider)->generate(new AIRequest(
            'assistant_ingest', 'Teste', 'Texto fictício', ['confidence' => 'number'], 'gpt-6-luna'
        ));

        $this->assertSame(0.99, $result->output['confidence']);
        Http::assertSent(fn (Request $request) => $request['model'] === 'gpt-6-luna');
    }
}
