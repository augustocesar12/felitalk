<?php

namespace App\Contracts\Messaging;

use App\Data\Messaging\ConnectionChallengeDTO;
use App\Data\Messaging\ConnectionStatusDTO;
use App\Models\WhatsappInstance;

interface MessagingConnectionProvider
{
    public function isConfigured(): bool;

    /** @return array{remote_id:string,token:string,payload:array<string,mixed>} */
    public function createConnection(string $name, string $token, ?string $correlationId = null): array;

    public function getConnectionStatus(WhatsappInstance $instance, ?string $correlationId = null): ConnectionStatusDTO;

    public function requestQrCode(WhatsappInstance $instance, string $webhookUrl, ?string $correlationId = null): ConnectionChallengeDTO;

    public function requestPairingCode(WhatsappInstance $instance, string $phone, string $webhookUrl, ?string $correlationId = null): ConnectionChallengeDTO;

    public function refreshQrCode(WhatsappInstance $instance, ?string $correlationId = null): ConnectionChallengeDTO;
}
