@extends('layouts.painel')
@section('title', 'Configurar assistente')
@section('content')
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4">Configuração do Assistente FeliTalk</h1>
        <a class="btn btn-outline-secondary" href="{{ route('assistant.index') }}">Voltar aos registros</a>
    </div>
    @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif
    @if($errors->any()) <div class="alert alert-danger">{{ $errors->first() }}</div> @endif
    <div class="card p-3 mb-3">
        <h2 class="h5">Número de WhatsApp</h2>
        <p>O assistente não altera a instância do atendimento nem do agendamento.</p>
        <form method="POST" action="{{ route('assistant.select') }}" class="mb-3">
            @csrf
            <input type="hidden" name="mode" value="shared">
            <button class="btn btn-primary" @disabled(!$channels->contains(fn ($c) => $c->mode === 'shared' && $c->is_active))>Usar número central FeliTalk</button>
            <small class="text-muted">Não precisa conectar seu número.</small>
        </form>
        @if(config('assistant.dedicated_enabled'))
            <form method="POST" action="{{ route('assistant.dedicated') }}" class="mb-2">@csrf
                <button class="btn btn-outline-primary">Conectar / verificar número exclusivo</button>
            </form>
            @if(session('assistant_qr'))
                <img src="{{ session('assistant_qr') }}" alt="QR Code para conexão exclusiva" width="220" height="220">
                <p>Após escanear, clique novamente em verificar.</p>
            @endif
            <form method="POST" action="{{ route('assistant.select') }}">@csrf
                <input type="hidden" name="mode" value="dedicated"><button class="btn btn-outline-secondary">Selecionar número exclusivo conectado</button>
            </form>
        @else
            <p class="text-muted mb-0">Número exclusivo: indisponível durante o piloto.</p>
        @endif
    </div>
    @if($configuration && $channel)
        <div class="card p-3 mb-3">
            <h2 class="h5">Grupo autorizado</h2>
            <form method="POST" action="{{ route('assistant.configure') }}" class="row g-2 mb-3">@csrf
                <input type="hidden" name="action" value="add_group">
                <div class="col-md-8"><label class="form-label" for="group_jid">JID exato do grupo</label><input id="group_jid" name="jid" placeholder="120…@g.us" required class="form-control"></div>
                <div class="col-md-4 align-self-end"><button class="btn btn-primary">Autorizar grupo</button></div>
            </form>
            @foreach($groups as $group)
                <div class="d-flex align-items-center gap-2 mb-2">{{ $group->chat_jid }} — {{ $group->is_active ? 'Ativo' : 'Revogado' }}
                    @if($group->is_active)<form method="POST" action="{{ route('assistant.configure') }}">@csrf
                        <input type="hidden" name="action" value="revoke_group"><input type="hidden" name="id" value="{{ $group->id }}"><button class="btn btn-sm btn-outline-danger">Revogar</button>
                    </form>@endif
                </div>
            @endforeach
        </div>
        <div class="card p-3 mb-3">
            <h2 class="h5">Participantes autorizados</h2>
            <form method="POST" action="{{ route('assistant.configure') }}" class="row g-2 mb-3">@csrf
                <input type="hidden" name="action" value="add_user">
                <div class="col-md-6"><label class="form-label" for="user_jid">JID do usuário</label><input id="user_jid" name="jid" placeholder="5511…@s.whatsapp.net" required class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="role">Permissão</label><select id="role" name="role" class="form-select"><option value="participant">Participante</option><option value="reviewer">Revisor</option></select></div>
                <div class="col-md-3 align-self-end"><button class="btn btn-primary">Autorizar usuário</button></div>
            </form>
            @foreach($users as $user)
                <div class="d-flex align-items-center gap-2 mb-2">{{ $user->sender_jid }} — {{ $user->role }} — {{ $user->is_active ? 'Ativo' : 'Revogado' }}
                    @if($user->is_active)<form method="POST" action="{{ route('assistant.configure') }}">@csrf
                        <input type="hidden" name="action" value="revoke_user"><input type="hidden" name="id" value="{{ $user->id }}"><button class="btn btn-sm btn-outline-danger">Revogar</button>
                    </form>@endif
                </div>
            @endforeach
        </div>
        <div class="card p-3">
            <h2 class="h5">Ativação</h2>
            <p>{{ $configuration->enabled ? 'Ativo na empresa' : 'Desativado na empresa' }}. Processamento global: {{ config('assistant.processing_enabled') ? 'habilitado' : 'desligado' }}.</p>
            <form method="POST" action="{{ route('assistant.configure') }}">@csrf
                <input type="hidden" name="action" value="{{ $configuration->enabled ? 'disable' : 'enable' }}">
                <button class="btn {{ $configuration->enabled ? 'btn-outline-danger' : 'btn-success' }}">{{ $configuration->enabled ? 'Desativar assistente' : 'Ativar assistente' }}</button>
            </form>
        </div>
    @endif
</div>
@endsection
