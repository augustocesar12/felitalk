<?php

namespace App\Exceptions;

use RuntimeException;

class MessagingConnectionException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        public readonly string $operation,
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerCode = null,
        public readonly bool $retryable = false,
        string $message = 'Falha na conexao com o provedor.',
        public readonly ?string $providerMessage = null,
    ) {
        parent::__construct($message);
    }

    public function safeMessage(): string
    {
        return match ($this->category) {
            'configuration' => 'A conexão automática ainda não foi configurada pela equipe da plataforma.',
            'authentication' => 'A configuração do provedor precisa ser revisada pela equipe da plataforma.',
            'not_found' => 'A instância do WhatsApp não está disponível. Tente gerar a conexão novamente.',
            'conflict' => 'A instância está em outro processo de conexão. Aguarde alguns instantes e tente novamente.',
            'rate_limit' => 'O provedor recebeu muitas tentativas. Aguarde um instante e tente novamente.',
            'timeout', 'unavailable', 'challenge_pending' => 'O provedor ainda está preparando a conexão. Tente novamente.',
            'provider_initialization_failed' => 'O serviço do WhatsApp não conseguiu iniciar a conexão. A equipe técnica precisa revisar o provider.',
            'invalid_response' => 'O provedor não retornou um código válido. Tente gerar novamente.',
            default => 'Não foi possível preparar a conexão agora. Tente novamente ou contate o suporte.',
        };
    }
}
