<div class="ft-instance-actions">
    <a href="{{ route('settings.whatsapp-instances.edit', $instance) }}" class="btn-outline-erpro"><i class="bi bi-chat-square-text"></i> Preferências</a>
    <form method="POST" action="{{ route('settings.whatsapp-instances.test', $instance) }}">@csrf
        <button type="submit" class="btn-outline-erpro"><i class="bi bi-wifi"></i> Verificar</button>
    </form>
    @if(($evolutionAllowed ?? false) && !$instance->isCloudApiProvider() && $instance->status !== 'connected')
        <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal" data-instance-id="{{ $instance->id }}" data-connection-intent="reconnect"><i class="bi bi-qr-code"></i> Reconectar por QR</button>
    @endif
    @if($instance->isMetaManagedCloudApi())
        <form method="POST" action="{{ route('settings.whatsapp-instances.disconnect-meta', $instance) }}" onsubmit="return confirm('Desconectar este número e apagar a credencial salva no FeliTalk?');">@csrf
            <input type="hidden" name="confirmation" value="disconnect">
            <button type="submit" class="btn-outline-erpro ft-danger-action"><i class="bi bi-x-circle"></i> Desconectar</button>
        </form>
    @endif
    <form method="POST" action="{{ route('settings.whatsapp-instances.destroy', $instance) }}" onsubmit="return confirm('Remover este canal do FeliTalk? Conversas e mensagens serão preservadas. A sessão no provider NÃO será desconectada; envios já em andamento não são cancelados.');">
        @csrf
        @method('DELETE')
        <input type="hidden" name="confirmation" value="remove">
        @if(($instanceReturnTo ?? null) === 'onboarding')<input type="hidden" name="return_to" value="onboarding">@endif
        <button type="submit" class="btn-outline-erpro ft-danger-action"><i class="bi bi-trash"></i> Remover canal</button>
    </form>
</div>
