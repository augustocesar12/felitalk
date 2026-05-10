@extends('layouts.painel')
@section('title', $title ?? 'Roadmap de Relatorios')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $title ?? 'Roadmap de Relatorios' }}</h1>
        <p>{{ $subtitle ?? 'Backlog de analytics, indicadores e evolucao do modulo de relatorios e SLA.' }}</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="{{ route('reports.index') }}" class="btn-outline-erpro">
            <i class="bi bi-arrow-left"></i> Voltar para Relatorios e SLA
        </a>
        <a href="{{ route('help.index') }}" class="btn-outline-erpro">
            <i class="bi bi-life-preserver"></i> Voltar para Ajuda
        </a>
    </div>
</div>

<div class="erpro-card report-roadmap-markdown">
    {!! $html !!}
</div>
@endsection

@push('styles')
<style>
    .report-roadmap-markdown {
        line-height: 1.75;
        color: #334155;
    }

    .report-roadmap-markdown h1,
    .report-roadmap-markdown h2,
    .report-roadmap-markdown h3 {
        color: #0f172a;
        font-weight: 700;
        margin-top: 1.5rem;
        margin-bottom: .75rem;
    }

    .report-roadmap-markdown h1 { font-size: 1.8rem; }
    .report-roadmap-markdown h2 { font-size: 1.35rem; }
    .report-roadmap-markdown h3 { font-size: 1.1rem; }

    .report-roadmap-markdown p,
    .report-roadmap-markdown ul,
    .report-roadmap-markdown ol {
        margin-bottom: .95rem;
    }

    .report-roadmap-markdown ul,
    .report-roadmap-markdown ol {
        padding-left: 1.25rem;
    }

    .report-roadmap-markdown li {
        margin-bottom: .35rem;
    }

    .report-roadmap-markdown hr {
        border: 0;
        border-top: 1px solid #e2e8f0;
        margin: 1.5rem 0;
    }

    .report-roadmap-markdown code {
        background: #eff6ff;
        color: #1d4ed8;
        padding: 2px 6px;
        border-radius: 6px;
        font-size: .92em;
    }
</style>
@endpush
