{{ $instance->displayPhoneNumber() ?: 'Aguardando confirmação' }}
@if($instance->isEvolutionProvider() && ($instance->settings['evolution_phone_identity_mismatch'] ?? false))
    <div style="font-size:12px;color:#92400e;margin-top:4px;" role="status">
        Número confirmado pelo provider. Cadastro anterior: {{ $instance->phone_number }}.
        Histórico preservado; o vínculo precisa de revisão técnica.
    </div>
@endif
