<?php

namespace App\Services\AI;

final class PromptCatalog
{
    public const VERSION = '1.0.0';

    public function for(string $feature): array
    {
        $base = 'Você é um copiloto de atendimento. Use somente os trechos fornecidos, não invente dados e responda em JSON válido conforme o schema. A decisão final sempre pertence ao atendente.';

        return match ($feature) {
            'summary' => ['prompt' => $base.' Resuma objetivamente o motivo, contexto e próximo passo.', 'schema' => ['summary' => 'string']],
            'intent' => ['prompt' => $base.' Classifique a intenção principal.', 'schema' => ['intent' => 'string', 'confidence' => 'number']],
            'topic' => ['prompt' => $base.' Identifique um tópico curto e reutilizável.', 'schema' => ['topic' => 'string', 'confidence' => 'number']],
            'reply' => ['prompt' => $base.' Sugira uma resposta editável; nunca presuma que será enviada.', 'schema' => ['reply' => 'string']],
            'opportunity' => ['prompt' => $base.' Avalie se existe oportunidade comercial sem criar registros.', 'schema' => ['likely' => 'boolean', 'title' => 'string', 'confidence' => 'number']],
            default => throw new \InvalidArgumentException('Unsupported AI feature.'),
        };
    }

    public function legacyTransferSummary(): string
    {
        return 'Você resume atendimentos em português do Brasil. Considere somente o atendimento atual enviado neste prompt. Priorize as últimas três mensagens do cliente, leve em conta respostas do atendente, status e menções de anexos. Não use atendimentos anteriores nem invente informações. Responda em duas linhas: "Resumo: ..." com no máximo 240 caracteres e "Humor: ..." com um único termo.';
    }
}
