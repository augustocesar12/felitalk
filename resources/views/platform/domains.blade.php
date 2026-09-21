@extends('layouts.platform')

@section('title', 'Domínios dos clientes')
@section('description', 'Aponte domínios ou subdomínios para a mesma instalação e resolva a empresa com isolamento por Host.')

@section('content')
<section class="panel">
    <h2>Novo domínio</h2>
    <form method="POST" action="{{ route('platform.domains.store') }}" class="stack-form">
        @csrf
        <label>Empresa<select name="organization_id">@foreach($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach</select></label>
        <label>Domínio ou subdomínio<input name="domain" placeholder="atendimento.cliente.com.br" required><small class="field-hint">Informe somente o host, sem https:// ou caminho.</small></label>
        <label class="check-line"><input type="checkbox" name="is_primary" value="1"> Domínio principal da empresa</label>
        <button type="submit">Cadastrar domínio</button>
    </form>
</section>

<section class="panel">
    <h2>Domínios cadastrados</h2>
    <div class="table-scroll"><table><thead><tr><th>Empresa</th><th>Domínio</th><th>Validação DNS</th><th>Status</th><th>Ações</th></tr></thead><tbody>
    @forelse($domains as $domain)
        <tr><td>{{ $domain->organization->name }}</td><td>{{ $domain->domain }}<br><small>{{ $domain->type }}</small></td><td><small>Host TXT:<br><code>_felitalk-verification.{{ $domain->domain }}</code><br>Valor:<br><code>{{ $domain->getRawOriginal('verification_token') }}</code></small></td><td><span class="badge {{ $domain->status === 'active' ? '' : 'warn' }}">{{ $domain->status }}</span><br><small>TLS: {{ $domain->ssl_status }}</small></td><td>@if($domain->status === 'pending_verification')<form method="POST" action="{{ route('platform.domains.verify', $domain) }}" style="display:inline">@csrf<button type="submit">Verificar DNS</button></form>@elseif($domain->status === 'pending_ssl')<form method="POST" action="{{ route('platform.domains.activate', $domain) }}" style="display:inline">@csrf<button type="submit">Confirmar TLS</button></form>@endif <form method="POST" action="{{ route('platform.domains.destroy', $domain) }}" style="display:inline">@csrf @method('DELETE')<button type="submit" class="secondary">Remover</button></form></td></tr>
    @empty<tr><td colspan="5" class="empty">Nenhum domínio adicional cadastrado.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endsection
