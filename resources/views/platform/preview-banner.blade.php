@if($platformView = request()->attributes->get('platform_view'))
@php($isConfigurationSupport = $platformView->access_mode === 'configure')
<div @class(['platform-preview-banner', 'configuration-support' => $isConfigurationSupport]) role="status"><span><strong>{{ $isConfigurationSupport ? 'Edição temporária auditada' : 'Somente leitura' }}</strong> · {{ auth()->user()->organization->name }} · {{ auth()->user()->name }} <small>até {{ $platformView->expires_at->format('H:i') }}</small></span><form method="POST" action="{{ route('platform.view.stop') }}">@csrf<button type="submit">Voltar ao super admin</button></form></div>
<style>.platform-preview-banner{position:fixed;inset:0 0 auto 0;z-index:2000;min-height:52px;padding:9px 18px;background:#0d534b;color:#fff;display:flex;justify-content:space-between;align-items:center;gap:12px;font-size:14px}.platform-preview-banner button{border:1px solid #fff8;border-radius:8px;padding:6px 12px;color:white;background:transparent;font:inherit}.platform-preview-banner small{opacity:.8;margin-left:8px}body:has(.platform-preview-banner){padding-top:64px}body:has(.platform-preview-banner) #sidebar{top:64px;height:calc(100vh - 64px)}body:has(.platform-preview-banner) #main-wrapper{min-height:calc(100vh - 64px);height:calc(100vh - 64px)}@media(max-width:650px){.platform-preview-banner{font-size:12px}.platform-preview-banner small{display:none}}</style>
<style>.platform-preview-banner.configuration-support{background:#8a4f08}</style>
<style>
body:has(.platform-preview-banner){--preview-height:64px;padding-top:var(--preview-height)}
body:has(.platform-preview-banner) #sidebar{top:var(--preview-height);height:calc(100vh - var(--preview-height))}
body:has(.platform-preview-banner) #main-wrapper{height:calc(100vh - var(--preview-height));min-height:0}
body:has(.platform-preview-banner):is(.conversation-workspace,.conversation-index-workspace) #main-content{height:calc(100vh - var(--preview-height))}
body:has(.platform-preview-banner) .atende-workspace{height:calc(100vh - var(--preview-height) - 36px);min-height:0}
</style>
<script>document.addEventListener('DOMContentLoaded',()=>{const banner=document.querySelector('.platform-preview-banner');const resize=()=>document.body.style.setProperty('--preview-height',`${banner.getBoundingClientRect().height}px`);resize();new ResizeObserver(resize).observe(banner);@if(!$isConfigurationSupport)document.querySelectorAll('form').forEach(form=>{if(!form.closest('.platform-preview-banner') && form.method.toLowerCase()!=='get'){form.querySelectorAll('input,textarea,select,button').forEach(el=>el.disabled=true);}});@endif});</script>
@elseif(auth()->user()?->isSuperAdmin())
<a href="{{ route('platform.dashboard') }}" style="position:fixed;bottom:14px;right:18px;z-index:1500;background:#087f6d;color:white;padding:10px 16px;border-radius:12px;font-size:14px;text-decoration:none;box-shadow:0 3px 15px #0002">Plataforma · Super admin ↗</a>
@endif
