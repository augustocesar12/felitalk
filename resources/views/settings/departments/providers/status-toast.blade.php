@php
    $currentProvider = (string) $department->payment_provider;
    $providerLabel = match ($currentProvider) {
        'pagbank' => 'PagBank',
        'abacatepay' => 'Abacate Pay',
        default => 'Não definido',
    };
    $providerConnected = $department->paymentProviderIsValidated();
@endphp

<div role="status" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 12px;margin-bottom:16px;border-radius:8px;background:{{ $providerConnected ? '#ecfdf5' : '#fff7ed' }};color:{{ $providerConnected ? '#166534' : '#9a3412' }};font-size:13px;box-shadow:0 2px 8px rgba(15,23,42,.08);">
    <div style="display:flex;align-items:center;gap:8px;">
        <i class="bi {{ $providerConnected ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill' }}"></i>
        <span>
            <strong>{{ $providerConnected ? 'Conectado' : 'Não conectado' }}</strong> · Provedor: {{ $providerLabel }}
        </span>
    </div>
</div>
