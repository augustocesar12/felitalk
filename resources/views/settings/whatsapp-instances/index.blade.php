@extends('layouts.painel')
@section('title', 'Instâncias WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>Instâncias WhatsApp</h1>
        <p>Configurações preparadas para futura integração com Evolution Go.</p>
    </div>
    <a href="{{ route('settings.whatsapp-instances.create') }}" class="btn-primary-erpro">
        <i class="bi bi-plus-circle"></i> Nova instância
    </a>
</div>

<div id="whatsappInstancesTableBlock" class="erpro-card table-responsive-erpro">
    @if($instances->isEmpty())
        <div style="text-align:center;padding:48px 0;color:#9ca3af;">
            <i class="bi bi-phone" style="font-size:34px;display:block;margin-bottom:12px;opacity:.5;"></i>
            <p style="font-size:14px;">Nenhuma instância WhatsApp cadastrada.</p>
            <a href="{{ route('settings.whatsapp-instances.create') }}" class="btn-primary-erpro" style="margin-top:8px;">
                <i class="bi bi-plus-circle"></i> Cadastrar instância
            </a>
        </div>
    @else
        <table class="table erpro-table js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
            <thead>
                <tr>
                    <th>Nome</th>
                    <th>Provider</th>
                    <th>Instância</th>
                    <th>Telefone</th>
                    <th>Status</th>
                    <th>Ativa</th>
                    <th class="no-sort" style="width:190px;">Ações</th>
                </tr>
            </thead>
            <tbody>
                @foreach($instances as $instance)
                    <tr>
                        <td>
                            <div style="font-weight:700;color:#111827;">{{ $instance->name }}</div>
                            <div style="font-size:12px;color:#9ca3af;">{{ $instance->base_url }}</div>
                        </td>
                        <td><span class="badge-erpro badge-blue">{{ $instance->provider }}</span></td>
                        <td style="font-family:'DM Mono',monospace;font-size:12.5px;">{{ $instance->instance_key }}</td>
                        <td>{{ $instance->phone_number ?: '-' }}</td>
                        <td>
                            <span class="badge-erpro {{ $instance->status === 'connected' ? 'badge-green' : ($instance->status === 'error' ? 'badge-red' : 'badge-gray') }}">
                                {{ $instance->status }}
                            </span>
                        </td>
                        <td>
                            <span class="badge-erpro {{ $instance->is_active ? 'badge-green' : 'badge-gray' }}">
                                {{ $instance->is_active ? 'Sim' : 'Não' }}
                            </span>
                        </td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <a href="{{ route('settings.whatsapp-instances.edit', $instance) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                    <i class="bi bi-pencil"></i> Editar
                                </a>
                                <form method="POST" action="{{ route('settings.whatsapp-instances.test', $instance) }}">
                                    @csrf
                                    <button type="submit" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                        <i class="bi bi-wifi"></i> Testar
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div style="margin-top:14px;">
            {{ $instances->links() }}
        </div>
    @endif
</div>
@endsection
