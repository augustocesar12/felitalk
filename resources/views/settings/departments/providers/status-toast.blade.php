@php
    $currentProvider = (string) $department->payment_provider;
    $providerLabel = match ($currentProvider) {
        'pagbank' => 'PagBank',
        'abacatepay' => 'Abacate Pay',
        default => 'Não definido',
    };
    $providerConnected = $currentProvider === 'pagbank'
        ? (($paymentSettings['connect_status'] ?? null) === 'connected')
        : $department->paymentProviderIsValidated();
    $pagBankApplicationReady = (bool) ($pagBankConnectApplication['configured'] ?? false);
@endphp

<div role="status" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 12px;margin-bottom:16px;border-radius:8px;background:{{ $providerConnected ? '#ecfdf5' : '#fff7ed' }};color:{{ $providerConnected ? '#166534' : '#9a3412' }};font-size:13px;box-shadow:0 2px 8px rgba(15,23,42,.08);">
    <div style="display:flex;align-items:center;gap:8px;">
        <i class="bi {{ $providerConnected ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill' }}"></i>
        <span><strong>{{ $providerConnected ? 'Conectado' : 'Não conectado' }}</strong> · Provedor: {{ $providerLabel }}</span>
    </div>

    @if($currentProvider === 'pagbank')
        <div style="display:flex;align-items:center;gap:8px;">
            @if($providerConnected)
                <form method="POST" action="{{ route('settings.departments.pagbank-connect.disconnect', $department) }}" data-swal-confirm="true" data-swal-title="Desconectar conta PagBank?">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn-outline-erpro" style="padding:5px 9px;font-size:12px;">Desconectar</button>
                </form>
            @elseif($pagBankApplicationReady)
                <a href="{{ route('settings.departments.pagbank-connect.redirect', $department) }}" class="btn-primary-erpro" style="padding:6px 10px;font-size:12px;">Conectar</a>
            @endif
        </div>
    @endif
</div>
