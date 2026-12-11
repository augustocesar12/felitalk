<?php

namespace Tests\Unit;

use App\Services\Automation\ServiceSchedulingTemplateRenderer;
use InvalidArgumentException;
use Tests\TestCase;

final class ServiceSchedulingTemplateRendererTest extends TestCase
{
    public function test_two_tenants_share_graph_but_not_context_or_credentials(): void
    {
        $renderer = app(ServiceSchedulingTemplateRenderer::class);
        $a = $renderer->render(101, 'America/Sao_Paulo', 'client-a', 'https://felitalk.example.test');
        $b = $renderer->render(202, 'America/Manaus', 'client-b', 'https://felitalk.example.test');
        $this->assertFalse($a['active']);
        $this->assertFalse($b['active']);
        $this->assertSame($a['connections'], $b['connections']);
        $nodes = fn ($workflow) => collect($workflow['nodes'])->keyBy('name');
        $an = $nodes($a);
        $bn = $nodes($b);
        $this->assertNotSame($an['Webhook']['parameters']['path'], $bn['Webhook']['parameters']['path']);
        $this->assertStringContainsString('"organization_id":101', $an['Configuration']['parameters']['jsCode']);
        $this->assertStringContainsString('"organization_id":202', $bn['Configuration']['parameters']['jsCode']);
        $this->assertStringContainsString('"timezone":"America/Manaus"', $bn['Configuration']['parameters']['jsCode']);
        $this->assertStringContainsString('organization_id: 202,', $bn['Synthetic Fixture']['parameters']['jsCode']);
        foreach ([$a, $b] as $workflow) {
            foreach ($workflow['nodes'] as $node) {
                $this->assertArrayNotHasKey('credentials', $node);
                $this->assertArrayNotHasKey('webhookId', $node);
            }
            $config = $nodes($workflow)['Configuration']['parameters']['jsCode'];
            foreach (['enable_ai_shadow', 'enable_backend_context', 'enable_structured_backend', 'enable_operational_bridge'] as $flag) {
                $this->assertStringContainsString('"'.$flag.'":false', $config);
            }
            $this->assertStringNotContainsString('pilot_organization_id', $config);
        }
        foreach (['Future Context API', 'Future Structured API', 'Operational Guided Turn'] as $name) {
            $headers = collect($bn[$name]['parameters']['headerParameters']['parameters'])->keyBy('name');
            $this->assertSame('client-b', $headers['X-Client-Id']['value']);
            $this->assertStringContainsString('https://felitalk.example.test', $bn[$name]['parameters']['url']);
        }
        $this->assertStringNotContainsString('client-a', json_encode($b, JSON_THROW_ON_ERROR));
    }

    public function test_export_rejects_invalid_origin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(ServiceSchedulingTemplateRenderer::class)->render(101, 'America/Sao_Paulo', 'client-a', 'https://example.test/?token=secret');
    }
}
