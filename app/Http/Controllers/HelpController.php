<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class HelpController extends Controller
{
    public function index(Request $request): View
    {
        return view('help.index');
    }

    public function reportsRoadmap(Request $request): View
    {
        $path = base_path('docs/relatorios-roadmap.md');
        abort_unless(is_file($path), 404);

        return view('help.reports-roadmap', [
            'html' => Str::markdown((string) file_get_contents($path)),
            'title' => 'Roadmap de Relatorios',
            'subtitle' => 'Backlog de analytics, indicadores e evolucao do modulo de relatorios e SLA.',
        ]);
    }

    public function productionReadiness(Request $request): View
    {
        $path = base_path('docs/producao-diagnostico.md');
        abort_unless(is_file($path), 404);

        return view('help.reports-roadmap', [
            'html' => Str::markdown((string) file_get_contents($path)),
            'title' => 'Diagnostico de Producao',
            'subtitle' => 'Checklist tecnico, seed minimo, metricas e pontos de atencao antes da publicacao.',
        ]);
    }
}
