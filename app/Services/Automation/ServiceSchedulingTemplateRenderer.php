<?php

namespace App\Services\Automation;

use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class ServiceSchedulingTemplateRenderer
{
    public const VERSION = '1.10.0-homologation.1';

    private const SOURCE = 'docs/n8n/FeliTalk_Agendamentos_Candidate_1.10.0_Group_Semantics.json';

    private const SOURCE_BLOB = '97c59c9e6bd7e7dfeeca08018a7dd06bc03a2077';

    /**
     * Render a reviewable, inactive n8n import. No network calls or secrets.
     * Credentials must be assigned in n8n by the authorized operator.
     */
    public function render(int $organizationId, string $timezone, string $clientId, string $baseUrl): array
    {
        $base = rtrim($baseUrl, '/');
        $parts = parse_url($base);
        if ($organizationId < 1 || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || ! preg_match('/^[A-Za-z0-9._:-]{1,190}$/D', $clientId)
            || ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || ! filter_var($parts['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || ($parts['path'] ?? '') !== '') {
            throw new InvalidArgumentException('Invalid tenant template configuration.');
        }

        $source = file_get_contents(base_path(self::SOURCE));
        if (! is_string($source) || ! hash_equals(self::SOURCE_BLOB, sha1('blob '.strlen($source)."\0".$source))) {
            throw new RuntimeException('Automation source changed; review and version the template before export.');
        }

        $workflow = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $path = 'felitalk-services-'.$organizationId.'-'.substr(hash('sha256', self::VERSION), 0, 12);
        $config = [
            'organization_id' => $organizationId,
            'timezone' => $timezone,
            'enable_ai_shadow' => false,
            'enable_backend_context' => false,
            'enable_structured_backend' => false,
            'minimum_ai_confidence' => 0.80,
            'enable_operational_bridge' => false,
        ];
        $json = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $configuration = 'const config='.$json.";\n"
            .'const eligible=$json.eligible===true && $json.organization_id===config.organization_id;'."\n"
            .'return {json:{...$json,eligible,config,context:$json.synthetic===true?$json.fixture_context??null:null,context_verified:false}};';
        $baseLiteral = json_encode($base, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $apiPrefix = '/api/v1/integrations/guided-scheduling/';
        $seen = [];
        foreach ($workflow['nodes'] as &$node) {
            unset($node['credentials'], $node['webhookId']);
            $name = $node['name'];
            $seen[] = $name;
            switch ($name) {
                case 'Webhook':
                    $node['parameters']['path'] = $path;
                    break;
                case 'Configuration':
                    $node['parameters']['jsCode'] = $configuration;
                    break;
                case 'Synthetic Fixture':
                    $code = $node['parameters']['jsCode'];
                    $code = str_replace('organization_id: 6,', 'organization_id: '.$organizationId.',', $code, $count);
                    if ($count !== 1) {
                        throw new RuntimeException('Unexpected fixture contract.');
                    }
                    $node['parameters']['jsCode'] = $code;
                    break;
                case 'Future Context API':
                    $node['parameters']['url'] = '={{ '.$baseLiteral.' + '.json_encode($apiPrefix.'conversations/', JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
                        .' + $json.conversation_id + "/context" }}';
                    $this->setClientId($node, $clientId);
                    break;
                case 'Future Structured API':
                    $node['parameters']['url'] = $base.$apiPrefix.'interpretations';
                    $this->setClientId($node, $clientId);
                    break;
                case 'Operational Guided Turn':
                    $node['parameters']['url'] = $base.$apiPrefix.'events';
                    $this->setClientId($node, $clientId);
                    break;
            }
        }
        unset($node);
        foreach (['Webhook', 'Configuration', 'Synthetic Fixture', 'Future Context API', 'Future Structured API', 'Operational Guided Turn'] as $required) {
            if (count(array_keys($seen, $required, true)) !== 1) {
                throw new RuntimeException('Unexpected automation template structure.');
            }
        }

        // Keep only execution graph and reviewed settings. Do not transfer
        // instance IDs, credentials, pinned data or installation metadata.
        return [
            'name' => 'FeliTalk Serviços - '.$organizationId.' - '.self::VERSION,
            'nodes' => $workflow['nodes'],
            'connections' => $workflow['connections'],
            'active' => false,
            'pinData' => new \stdClass,
            'settings' => $workflow['settings'],
        ];
    }

    private function setClientId(array &$node, string $clientId): void
    {
        $count = 0;
        foreach ($node['parameters']['headerParameters']['parameters'] as &$header) {
            if ($header['name'] === 'X-Client-Id') {
                $header['value'] = $clientId;
                $count++;
            }
        }
        unset($header);
        if ($count !== 1) {
            throw new RuntimeException('Unexpected integration header contract.');
        }
    }
}
