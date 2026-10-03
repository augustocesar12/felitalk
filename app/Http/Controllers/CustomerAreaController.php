<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerAreaController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $periods = [
            '7d' => 'Últimos 7 dias',
            '30d' => 'Últimos 30 dias',
            '90d' => 'Últimos 90 dias',
            'current_month' => 'Mês atual',
        ];
        $selectedPeriod = array_key_exists((string) $request->query('period'), $periods)
            ? (string) $request->query('period')
            : '30d';

        $organization = $request->user()->organization;

        return view('customer-area.index', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'hasMetaEntitlement' => $organization->hasFeature('whatsapp_meta'),
            // Fase 1: todos os números abaixo são exclusivamente demonstrativos.
            // A Fase 2 substituirá esta estrutura central por métricas locais reais.
            'demoMetrics' => $this->demoMetrics(),
        ]);
    }

    /** @return array<string, mixed> */
    private function demoMetrics(): array
    {
        $messageChart = [
            ['label' => '01', 'sent' => 710, 'received' => 620],
            ['label' => '04', 'sent' => 880, 'received' => 790],
            ['label' => '07', 'sent' => 760, 'received' => 690],
            ['label' => '10', 'sent' => 1040, 'received' => 910],
            ['label' => '13', 'sent' => 930, 'received' => 860],
            ['label' => '16', 'sent' => 1180, 'received' => 990],
            ['label' => '19', 'sent' => 1090, 'received' => 960],
            ['label' => '22', 'sent' => 1260, 'received' => 1120],
            ['label' => '25', 'sent' => 1170, 'received' => 1060],
            ['label' => '28', 'sent' => 1320, 'received' => 1190],
        ];

        return [
            'summary' => [
                'plan' => ['label' => 'FeliTalk Professional', 'status' => 'Plano ativo'],
                'sent' => ['value' => '12.480', 'change' => '12%'],
                'received' => ['value' => '10.934', 'change' => '8%'],
                'ai_consumption' => ['value' => 'R$ 184,32', 'caption' => 'Resumo demonstrativo'],
                'meta_cost' => ['value' => 'R$ 326,80', 'caption' => 'Resumo demonstrativo'],
            ],
            'limits' => [
                ['icon' => 'bi-people', 'name' => 'Atendentes', 'usage' => '8 / 10', 'percent' => 80, 'state' => 'attention'],
                ['icon' => 'bi-diagram-3', 'name' => 'Departamentos', 'usage' => '4 / 6', 'percent' => 67, 'state' => 'normal'],
                ['icon' => 'bi-broadcast-pin', 'name' => 'Canais ativos', 'usage' => '1 / 2', 'percent' => 50, 'state' => 'normal'],
                ['icon' => 'bi-cloud', 'name' => 'Armazenamento', 'usage' => '12,6 GB / 20 GB', 'percent' => 63, 'state' => 'normal'],
                ['icon' => 'bi-lightning-charge', 'name' => 'Automações', 'usage' => '23 / 100', 'percent' => 23, 'state' => 'normal'],
            ],
            'message_chart' => [
                'points' => $messageChart,
                'max' => max(array_map(fn (array $point): int => max($point['sent'], $point['received']), $messageChart)),
            ],
            'ai_costs' => [
                'total' => 'R$ 184,32',
                'items' => [
                    ['label' => 'Classificação', 'value' => 'R$ 72,10'],
                    ['label' => 'Resumos', 'value' => 'R$ 64,80'],
                    ['label' => 'Automações', 'value' => 'R$ 47,42'],
                ],
            ],
            'meta_costs' => [
                'total' => 'R$ 326,80',
                'items' => [
                    ['label' => 'Utilidade', 'value' => 'R$ 142,40', 'percent' => 44],
                    ['label' => 'Marketing', 'value' => 'R$ 98,60', 'percent' => 30],
                    ['label' => 'Autenticação', 'value' => 'R$ 52,30', 'percent' => 16],
                    ['label' => 'Serviço', 'value' => 'R$ 33,50', 'percent' => 10],
                ],
            ],
        ];
    }
}
