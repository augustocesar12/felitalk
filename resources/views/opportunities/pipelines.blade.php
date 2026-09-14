@extends('layouts.portal')

@section('content')
<div class="container-erpro">
    <div class="page-header-erpro"><div><h1>Pipelines</h1><p>Etapas configuráveis por empresa, sem categorias de segmento.</p></div></div>
    <section class="card-erpro" style="padding:18px;margin-bottom:20px;">
        <form method="POST" action="{{ route('opportunities.pipelines.store') }}" class="form-grid">
            @csrf
            <label>Nome<input name="name" required maxlength="255"></label>
            <label>Descrição<input name="description" maxlength="2000"></label>
            <button class="btn-erpro btn-primary-erpro">Criar pipeline</button>
        </form>
    </section>
    @foreach($pipelines as $pipeline)
        <section class="card-erpro" style="padding:18px;margin-bottom:16px;">
            <h2>{{ $pipeline->name }}</h2>
            <form method="POST" action="{{ route('opportunities.pipelines.stages.store', $pipeline) }}" class="form-grid">
                @csrf
                <label>Etapa<input name="name" required></label>
                <label>Chave<input name="key" required pattern="[A-Za-z0-9_-]+"></label>
                <label>Tipo<select name="type"><option value="open">Aberta</option><option value="won">Ganha</option><option value="lost">Perdida</option></select></label>
                <label>Probabilidade<input name="default_probability" type="number" min="0" max="100" required></label>
                <button class="btn-erpro btn-primary-erpro">Adicionar etapa</button>
            </form>
            <ol>@foreach($pipeline->stages as $stage)<li>{{ $stage->name }} — {{ $stage->default_probability }}%</li>@endforeach</ol>
        </section>
    @endforeach
</div>
@endsection
