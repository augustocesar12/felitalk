<div class="ft-instance-actions">
    <a href="{{ route('settings.whatsapp-instances.edit', $instance) }}" class="btn-outline-erpro"><i class="bi bi-chat-square-text"></i> Preferências</a>
    <form method="POST" action="{{ route('settings.whatsapp-instances.test', $instance) }}">@csrf
        <button type="submit" class="btn-outline-erpro"><i class="bi bi-wifi"></i> Verificar</button>
    </form>
    @if(!$instance->isCloudApiProvider() && $instance->status !== 'connected')
        <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal" data-instance-id="{{ $instance->id }}"><i class="bi bi-qr-code"></i> Conectar por QR</button>
    @endif
    @if($instance->isCloudApiProvider() && ($instance->settings['cloud_api_connection_mode'] ?? null) === 'embedded_signup')
        <form method="POST" action="{{ route('settings.whatsapp-instances.disconnect-meta', $instance) }}" onsubmit="return confirm('Desconectar este número e apagar a credencial salva no FeliTalk?');">@csrf
            <input type="hidden" name="confirmation" value="disconnect">
            <button type="submit" class="btn-outline-erpro ft-danger-action"><i class="bi bi-x-circle"></i> Desconectar</button>
        </form>
    @endif
</div>
