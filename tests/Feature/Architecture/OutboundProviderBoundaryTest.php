<?php

namespace Tests\Feature\Architecture;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OutboundProviderBoundaryTest extends TestCase
{
    #[Test]
    public function provider_services_are_restricted_to_explicit_infrastructure_boundaries(): void
    {
        $allowed = [
            'app/Http/Controllers/EvolutionGoWebhookController.php',
            'app/Http/Controllers/WhatsAppCloudApiWebhookController.php',
            'app/Http/Controllers/WhatsappInstanceController.php',
            'app/Services/Messaging/Adapters/EvolutionAdapter.php',
            'app/Services/Messaging/Adapters/MetaCloudApiAdapter.php',
            'app/Services/Messaging/IncomingMessageProcessor.php',
            'app/Services/WhatsApp/ConversationAttachmentService.php',
            'app/Services/WhatsApp/EvolutionGoService.php',
            'app/Services/WhatsApp/OutboundMessageRetryService.php',
            'app/Services/WhatsApp/TransferNotificationService.php',
            'app/Services/WhatsApp/WhatsAppCloudApiService.php',
        ];
        $violations = [];

        foreach ([app_path('Http/Controllers'), app_path('Services')] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $relative = str_replace('\\', '/', str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()));
                if (in_array($relative, $allowed, true)) {
                    continue;
                }

                $contents = file_get_contents($file->getPathname());
                if (preg_match('/\b(?:EvolutionGoService|WhatsAppCloudApiService)\b/', (string) $contents)) {
                    $violations[] = $relative;
                }
            }
        }

        $this->assertSame([], $violations, 'Direct provider dependencies found outside the explicit infrastructure allowlist.');
    }
}
