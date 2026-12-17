<?php

return [
    'ui' => [
        // O backend assistivo permanece disponível para validação controlada,
        // mas o painel só aparece depois da liberação explícita do produto.
        'ai_copilot' => (bool) env('AI_COPILOT_UI_ENABLED', false),
    ],
    'catalog' => [
        'school' => ['label' => 'Módulo escolar legado', 'legacy_key' => 'school'],
        'attendance' => ['label' => 'Atendimento', 'legacy_key' => 'conversations'],
        'automation' => ['label' => 'Automação', 'legacy_key' => 'automation_advanced'],
        'opportunities' => ['label' => 'Oportunidades', 'legacy_key' => 'crm'],
        'payments' => ['label' => 'Pagamentos', 'legacy_key' => 'payments'],
        'ai' => ['label' => 'Inteligência assistiva', 'legacy_key' => 'ai_summary'],
        'felimeet' => ['label' => 'FeliMeet', 'legacy_key' => 'felimeet'],
        'assistant.enabled' => ['label' => 'Assistente FeliTalk', 'legacy_key' => 'assistant.enabled'],
        'scheduling.enabled' => ['label' => 'Agenda Integrada', 'legacy_key' => 'scheduling.enabled'],
    ],
];
