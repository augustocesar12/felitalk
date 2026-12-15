@extends('layouts.painel')
@section('title', 'Configurações de notificações')
@section('content')
<div class="page-header">
    <div><h1>Configurações de notificações</h1><p>Personalize os avisos do FeliTalk neste navegador.</p></div>
    <a href="{{ route('notifications.index') }}" class="btn-outline-erpro"><i class="bi bi-bell"></i> Ver notificações</a>
</div>
<div class="erpro-card" id="attendanceAlertPreferences">
    <div class="row g-4">
        <div class="col-lg-6">
            <h2 class="h5">Alertas de atendimento</h2>
            <div class="form-check form-switch my-3"><input type="checkbox" class="form-check-input" id="attendanceVisualAlerts"><label class="form-check-label" for="attendanceVisualAlerts">Avisos visuais e contador na aba</label></div>
            <div class="form-check form-switch my-3"><input type="checkbox" class="form-check-input" id="attendanceSoundAlerts"><label class="form-check-label" for="attendanceSoundAlerts">Som de novas mensagens e atendimentos</label></div>
            <p class="text-muted small">O toque é silenciado enquanto a central de atendimento está visível e em foco. Em outra tela, aba ou aplicação, o toque é solicitado para novos eventos. Os avisos visuais continuam independentes.</p>
            <div id="attendanceSoundStatus" class="small mb-3" role="status">Aguardando eventos sonoros.</div>
            <label class="form-label-erpro" for="attendanceSoundTone">Toque de notificação</label>
            <select class="form-control-erpro" id="attendanceSoundTone"><option value="felitalk">FeliTalk — assinatura melódica</option><option value="suave">FeliTalk — suave</option><option value="pulso">FeliTalk — pulso duplo</option></select>
            <label class="form-label-erpro mt-3" for="attendanceSoundVolume">Volume: <span id="attendanceVolumeValue">65%</span></label>
            <input type="range" class="form-range" id="attendanceSoundVolume" min="10" max="100" step="5" value="65">
            <button type="button" class="btn-outline-erpro mt-2" id="attendanceSoundTest"><i class="bi bi-play-circle"></i> Ouvir toque</button>
            <p class="text-muted small mt-3 mb-0">Preferências salvas automaticamente para sua conta, organização e navegador. O volume final depende também do sistema operacional.</p>
        </div>
        <div class="col-lg-6">
            <h2 class="h5">Notificações do navegador</h2>
            <p class="text-muted">Permita os avisos do site e habilite os banners do navegador nas configurações do Windows.</p>
            <button type="button" class="btn-outline-erpro" id="attendanceBrowserAlerts">Ativar avisos do navegador</button>
            <div id="attendanceNativeStatus" class="small mt-3" role="status"></div>
            <div id="attendancePollStatus" class="small mt-2" role="status">Aguardando consulta de alertas…</div>
            <div class="d-flex flex-wrap gap-2 mt-3"><button type="button" class="btn-outline-erpro" id="attendanceNativeTest">Testar popup nativo agora</button><button type="button" class="btn-primary-erpro" id="attendanceTestAlerts">Testar alertas em 5 segundos</button></div>
            <div class="small mt-3" id="attendanceAlertHint" role="status" aria-live="polite"></div>
            <p class="text-muted small mt-3">Mantenha uma aba do FeliTalk aberta. O navegador pode atrasar avisos em segundo plano. Os testes não enviam mensagens pelo WhatsApp.</p>
        </div>
    </div>
</div>
@endsection
