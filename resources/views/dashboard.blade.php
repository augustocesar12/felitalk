@extends('layouts.painel')
@section('title', 'Dashboard')
@section('content')
<div class="container-erpro">
    <h1>Visão do atendimento</h1>
    <p>Resumo dos atendimentos aos quais você tem acesso.</p>
    <div class="row g-3">
        @foreach(['all' => ['Atendimentos', $stats->total], 'waiting' => ['Aguardando', $stats->waiting ?? 0], 'mine' => ['Meus atendimentos ativos', $mine], 'unread' => ['Mensagens não lidas', $stats->unread]] as $filter => [$label, $value])
        <div class="col-6 col-lg-3">
            <a class="card-erpro p-3 d-block" href="{{ route('conversations.index', ['filter' => $filter]) }}">
                <span>{{ $label }}</span><strong class="d-block fs-2">{{ $value }}</strong>
            </a>
        </div>
        @endforeach
    </div>
</div>
@endsection
