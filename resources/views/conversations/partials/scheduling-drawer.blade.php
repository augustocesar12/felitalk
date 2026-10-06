<div class="offcanvas offcanvas-end ft-scheduling-drawer" tabindex="-1" id="schedulingDrawer" aria-labelledby="schedulingDrawerTitle" data-bs-backdrop="static">
    <div class="offcanvas-header">
        <div><small>Agenda Integrada</small><h5 id="schedulingDrawerTitle">Agendar para {{ $displayName }}</h5></div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Fechar"></button>
    </div>
    <div class="offcanvas-body">
        <div id="schedulingAlert" class="ft-scheduling-alert" role="alert" hidden></div>

        <section class="ft-scheduling-step" aria-labelledby="schedulingCustomerTitle">
            <div class="ft-scheduling-step-title"><span>1</span><strong id="schedulingCustomerTitle">Cliente</strong></div>
            <div id="schedulingLinkedCustomer" class="atende-summary-box is-empty"><span>Consultando vínculo com o ERPRO...</span></div>
            <div id="schedulingCustomerResolution" hidden>
                <label for="schedulingCustomerQuery">Pesquisar cliente por nome, telefone ou e-mail</label>
                <div class="ft-scheduling-inline"><input id="schedulingCustomerQuery" class="form-control-erpro" value="{{ $conversation->contact?->phone }}"><button type="button" id="schedulingCustomerSearch" class="btn-outline-erpro">Pesquisar</button></div>
                <div id="schedulingCustomerResults" class="ft-scheduling-results" aria-live="polite"></div>
                <details class="ft-scheduling-create">
                    <summary>Criar cliente no ERPRO</summary>
                    <label for="schedulingCustomerName">Nome</label><input id="schedulingCustomerName" class="form-control-erpro" value="{{ $conversation->contact?->name }}">
                    <label for="schedulingCustomerPhone">Telefone</label><input id="schedulingCustomerPhone" class="form-control-erpro" value="{{ $conversation->contact?->phone }}">
                    <label for="schedulingCustomerEmail">E-mail</label><input id="schedulingCustomerEmail" type="email" class="form-control-erpro" value="{{ $conversation->contact?->email }}">
                    <label class="ft-scheduling-confirm"><input id="schedulingCustomerConfirmed" type="checkbox"> Confirmo a criação deste cliente no ERPRO.</label>
                    <button type="button" id="schedulingCustomerCreate" class="btn-primary-erpro">Criar cliente e vincular</button>
                </details>
            </div>
        </section>

        <section class="ft-scheduling-step" aria-labelledby="schedulingServiceTitle">
            <div class="ft-scheduling-step-title"><span>2</span><strong id="schedulingServiceTitle">Serviço</strong></div>
            <label class="visually-hidden" for="schedulingService">Serviço</label>
            <select id="schedulingService" class="form-control-erpro" disabled><option value="">Selecione o serviço</option></select>
        </section>

        <section class="ft-scheduling-step" aria-labelledby="schedulingProfessionalTitle">
            <div class="ft-scheduling-step-title"><span>3</span><strong id="schedulingProfessionalTitle">Profissional</strong></div>
            <label class="visually-hidden" for="schedulingProfessional">Profissional</label>
            <select id="schedulingProfessional" class="form-control-erpro" disabled><option value="">Selecione o profissional</option></select>
        </section>

        <section class="ft-scheduling-step" aria-labelledby="schedulingDateTitle">
            <div class="ft-scheduling-step-title"><span>4</span><strong id="schedulingDateTitle">Data e horário</strong></div>
            <label for="schedulingDate">Data</label><input id="schedulingDate" type="date" class="form-control-erpro" disabled>
            <div id="schedulingSlots" class="ft-scheduling-slots" role="group" aria-label="Horários disponíveis"></div>
        </section>

        <section class="ft-scheduling-step" id="schedulingReview" aria-labelledby="schedulingReviewTitle" hidden>
            <div class="ft-scheduling-step-title"><span>5</span><strong id="schedulingReviewTitle">Revisão</strong></div>
            <dl class="atende-details" id="schedulingReviewDetails"></dl>
            <button type="button" id="schedulingConfirm" class="btn-primary-erpro">Confirmar agendamento</button>
        </section>

        <section id="schedulingSuccess" class="ft-scheduling-success" hidden aria-live="polite">
            <i class="bi bi-check-circle-fill"></i><strong>Agendamento criado</strong><span id="schedulingSuccessDetails"></span>
            <div class="ft-scheduling-success-actions"><button type="button" id="schedulingSendConfirmation" class="btn-primary-erpro">Enviar confirmação</button><button type="button" data-scheduling-open-erpro class="btn-outline-erpro">Abrir agenda completa ↗</button></div>
        </section>
    </div>
</div>

@push('styles')
<style>
.ft-scheduling-header-action{display:inline-flex;align-items:center;gap:6px;white-space:nowrap}.ft-scheduling-drawer{width:min(520px,100vw)!important}.ft-scheduling-drawer .offcanvas-header{border-bottom:1px solid #e5e7eb}.ft-scheduling-drawer h5{margin:2px 0 0}.ft-scheduling-step{padding:14px 0;border-bottom:1px solid #e5e7eb}.ft-scheduling-step-title{display:flex;align-items:center;gap:8px;margin-bottom:10px}.ft-scheduling-step-title>span{display:grid;place-items:center;width:24px;height:24px;border-radius:50%;background:#e8eefc;color:#2446a8;font-weight:700}.ft-scheduling-inline{display:flex;gap:8px}.ft-scheduling-inline input{flex:1}.ft-scheduling-results{display:grid;gap:6px;margin-top:8px}.ft-scheduling-result{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:9px;border:1px solid #dbe2ee;border-radius:10px;background:#fff;text-align:left}.ft-scheduling-result span{display:block;color:#64748b;font-size:.83rem}.ft-scheduling-create{margin-top:10px}.ft-scheduling-create label{display:block;margin:8px 0 4px}.ft-scheduling-confirm{display:flex!important;gap:7px;align-items:center}.ft-scheduling-slots{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}.ft-scheduling-slot{border:1px solid #cbd5e1;border-radius:9px;padding:8px 12px;background:#fff}.ft-scheduling-slot[aria-pressed=true]{background:#2446a8;color:#fff;border-color:#2446a8}.ft-scheduling-alert{padding:10px 12px;border-radius:10px;background:#fff1f2;color:#9f1239;margin-bottom:10px}.ft-scheduling-success{display:grid;gap:10px;text-align:center;padding:24px 12px}.ft-scheduling-success>i{font-size:2.2rem;color:#16a34a}.ft-scheduling-success-actions{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}.ft-scheduling-step button[disabled]{opacity:.6;cursor:wait}@media(max-width:720px){.ft-scheduling-header-action span{display:none}.ft-scheduling-drawer{width:100vw!important}.ft-scheduling-inline{align-items:stretch}.ft-scheduling-inline button{flex:0 0 auto}}
</style>
@endpush

@push('scripts')
<script>
(() => {
    const root = document.getElementById('schedulingDrawer'); if (!root) return;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const endpoints = {
        state:@json(route('conversations.scheduling.state',$conversation)), services:@json(route('conversations.scheduling.services',$conversation)),
        professionals:@json(route('conversations.scheduling.professionals',$conversation)), availability:@json(route('conversations.scheduling.availability',$conversation)),
        search:@json(route('conversations.scheduling.customers.search',$conversation)), customers:@json(route('conversations.scheduling.customers.store',$conversation)),
        link:@json(route('conversations.scheduling.customer-link.store',$conversation)), appointments:@json(route('conversations.scheduling.appointments.store',$conversation)),
        sso:@json(route('conversations.scheduling.sso.store',$conversation)),
    };
    const el = id => document.getElementById(id), schedulingTimezone=@json($conversation->organization->timezone ?: config('app.timezone')), state={customer:null,services:[],professionals:[],slot:null,appointment:null,dirty:false};
    const alertBox=el('schedulingAlert'), service=el('schedulingService'), professional=el('schedulingProfessional'), date=el('schedulingDate'), slots=el('schedulingSlots');
    date.min = new Intl.DateTimeFormat('en-CA',{timeZone:schedulingTimezone,year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
    const message = (text='') => { alertBox.hidden=!text; alertBox.textContent=text; };
    async function request(url, options={}) {
        const response=await fetch(url,{credentials:'same-origin',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':csrf,...(options.headers||{})},...options});
        const data=await response.json().catch(()=>({}));
        if(!response.ok) throw new Error(data.message || data.error?.message || (response.status===419?'Sua sessão expirou. Atualize a página.':'Não foi possível concluir esta operação.'));
        return data;
    }
    const post=(url,body)=>request(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});
    const formatWhen=value=>new Intl.DateTimeFormat('pt-BR',{dateStyle:'short',timeStyle:'short',timeZone:schedulingTimezone}).format(new Date(value));
    function updateCard(data) {
        const status=el('schedulingCardStatus'), details=el('schedulingCardDetails'); if(!status)return;
        if(!data.linked){status.textContent='Cliente ERPRO não vinculado.';details.textContent='Use Agendar para localizar ou criar o cliente.';return;}
        const next=data.appointments?.[0]; if(!next){status.textContent='Nenhum agendamento futuro.';details.textContent=data.customer?.name||'';return;}
        status.textContent=next.service?.name||'Agendamento'; details.textContent=`${formatWhen(next.starts_at)} · ${next.professional?.name||''} · ${next.status_label||next.status}`;
    }
    async function loadState() {
        message(); el('schedulingLinkedCustomer').innerHTML='<span>Consultando vínculo com o ERPRO...</span>';
        try { const {data}=await request(endpoints.state); updateCard(data); state.customer=data.customer;
            if(data.linked){el('schedulingLinkedCustomer').classList.remove('is-empty');el('schedulingLinkedCustomer').innerHTML=`<strong>${escapeHtml(data.customer.name||'Cliente ERPRO')}</strong><span>${escapeHtml(data.customer.phone||data.customer.email||'Cliente vinculado')}</span>`;el('schedulingCustomerResolution').hidden=true;await loadServices();}
            else {el('schedulingLinkedCustomer').innerHTML='<strong>Cliente ERPRO não vinculado</strong><span>Pesquise uma correspondência ou crie o cliente após conferir os dados.</span>';el('schedulingCustomerResolution').hidden=false;service.disabled=true; if(el('schedulingCustomerQuery').value.trim().length>=3) searchCustomers();}
        } catch(error){message(error.message);el('schedulingLinkedCustomer').innerHTML='<strong>Agenda indisponível</strong><span>Tente novamente em instantes.</span>';const s=el('schedulingCardStatus');if(s)s.textContent='ERPRO indisponível.';}
    }
    async function loadServices(){service.disabled=true;service.innerHTML='<option>Carregando serviços...</option>';try{const {data}=await request(endpoints.services);state.services=data||[];service.innerHTML='<option value="">Selecione o serviço</option>'+state.services.map(x=>`<option value="${x.id}">${escapeHtml(x.name)} · ${x.duration_minutes} min</option>`).join('');service.disabled=false;if(!state.services.length)message('Nenhum serviço ativo está disponível no ERPRO.');}catch(e){message(e.message);service.innerHTML='<option value="">Serviços indisponíveis</option>';}}
    async function searchCustomers(){const q=el('schedulingCustomerQuery').value.trim();if(q.length<3){message('Digite ao menos 3 caracteres para pesquisar.');return;}const box=el('schedulingCustomerResults');box.textContent='Pesquisando...';message();try{const {data}=await request(endpoints.search+'?q='+encodeURIComponent(q));if(!data.length){box.innerHTML='<span>Nenhum cliente encontrado. Confira os dados e use Criar cliente.</span>';return;}box.innerHTML=data.map(x=>`<button type="button" class="ft-scheduling-result" data-customer='${escapeAttr(JSON.stringify(x))}'><strong>${escapeHtml(x.name)}</strong><span>${escapeHtml(x.phone||x.email||'Sem telefone/e-mail')}</span><i class="bi bi-link-45deg"></i></button>`).join('');box.querySelectorAll('[data-customer]').forEach(button=>button.onclick=()=>link(JSON.parse(button.dataset.customer),button));}catch(e){box.textContent='';message(e.message);}}
    async function link(customer,button){message();if(button)button.disabled=true;try{await post(endpoints.link,customer);await loadState();}catch(e){message(e.message);if(button)button.disabled=false;}}
    el('schedulingCustomerSearch').onclick=searchCustomers;
    ['schedulingCustomerQuery','schedulingCustomerName','schedulingCustomerPhone','schedulingCustomerEmail'].forEach(id=>el(id).addEventListener('input',()=>{state.dirty=true;}));
    el('schedulingCustomerCreate').onclick=async()=>{const button=el('schedulingCustomerCreate');if(!el('schedulingCustomerConfirmed').checked){message('Confirme a criação do cliente antes de continuar.');return;}button.disabled=true;try{await post(endpoints.customers,{name:el('schedulingCustomerName').value,phone:el('schedulingCustomerPhone').value,email:el('schedulingCustomerEmail').value||null,confirmed:true});await loadState();}catch(e){message(e.message);}finally{button.disabled=false;}};
    service.onchange=async()=>{state.dirty=true;professional.disabled=true;date.disabled=true;slots.innerHTML='';state.slot=null;el('schedulingReview').hidden=true;if(!service.value)return;professional.innerHTML='<option>Carregando profissionais...</option>';try{const {data}=await request(endpoints.professionals+'?service_id='+service.value);state.professionals=data||[];professional.innerHTML='<option value="">Selecione o profissional</option>'+state.professionals.map(x=>`<option value="${x.id}">${escapeHtml(x.name)}${x.specialty?' · '+escapeHtml(x.specialty):''}</option>`).join('');professional.disabled=false;if(!state.professionals.length)message('Nenhum profissional atende este serviço.');}catch(e){message(e.message);professional.innerHTML='<option>Profissionais indisponíveis</option>';}};
    professional.onchange=()=>{state.dirty=true;date.disabled=!professional.value;slots.innerHTML='';state.slot=null;el('schedulingReview').hidden=true;if(date.value&&professional.value)loadSlots();}; date.onchange=()=>{state.dirty=true;loadSlots();};
    async function loadSlots(){if(!service.value||!professional.value||!date.value)return;state.slot=null;el('schedulingReview').hidden=true;slots.textContent='Consultando disponibilidade real...';message();try{const url=endpoints.availability+`?service_id=${service.value}&professional_id=${professional.value}&date=${date.value}`;const {data}=await request(url);if(!data.length){slots.textContent='Nenhum horário disponível nesta data.';return;}slots.innerHTML=data.map(x=>`<button type="button" class="ft-scheduling-slot" data-start="${x.starts_at}" aria-pressed="false">${x.time}</button>`).join('');slots.querySelectorAll('button').forEach(button=>button.onclick=()=>selectSlot(button));}catch(e){slots.textContent='';message(e.message);}}
    function selectSlot(button){state.dirty=true;slots.querySelectorAll('button').forEach(x=>x.setAttribute('aria-pressed','false'));button.setAttribute('aria-pressed','true');state.slot=button.dataset.start;const s=state.services.find(x=>String(x.id)===service.value),p=state.professionals.find(x=>String(x.id)===professional.value);el('schedulingReviewDetails').innerHTML=`<div><dt>Cliente</dt><dd>${escapeHtml(state.customer?.name||'')}</dd></div><div><dt>Serviço</dt><dd>${escapeHtml(s?.name||'')}</dd></div><div><dt>Profissional</dt><dd>${escapeHtml(p?.name||'')}</dd></div><div><dt>Data e horário</dt><dd>${formatWhen(state.slot)}</dd></div>`;el('schedulingReview').hidden=false;}
    el('schedulingConfirm').onclick=async()=>{const button=el('schedulingConfirm');if(!state.slot)return;button.disabled=true;message();try{const key=crypto.randomUUID?crypto.randomUUID():`${Date.now()}-xxxx-4xxx-yxxx-xxxxxxxxxxxx`.replace(/[xy]/g,c=>{const r=Math.random()*16|0;return(c==='x'?r:(r&3|8)).toString(16)});const {data}=await post(endpoints.appointments,{service_id:Number(service.value),professional_id:Number(professional.value),starts_at:state.slot,idempotency_key:key});state.appointment=data;el('schedulingReview').hidden=true;el('schedulingSuccess').hidden=false;el('schedulingSuccessDetails').textContent=`${data.service.name} · ${formatWhen(data.starts_at)} · ${data.professional.name}`;await refreshCard();}catch(e){message(e.message);if(e.message.includes('indisponível'))loadSlots();}finally{button.disabled=false;}};
    async function refreshCard(){try{const {data}=await request(endpoints.state);updateCard(data);}catch(_){}}
    el('schedulingSendConfirmation').onclick=()=>{const composer=el('replyBody');if(composer&&state.appointment?.confirmation_message){composer.value=state.appointment.confirmation_message;bootstrap.Offcanvas.getOrCreateInstance(root).hide();composer.focus();composer.dispatchEvent(new Event('input',{bubbles:true}));}};
    document.querySelectorAll('[data-scheduling-open-erpro]').forEach(button=>button.onclick=async()=>{const popup=window.open('about:blank','_blank');try{const {data}=await post(endpoints.sso,{target:'/scheduling'});if(popup){popup.opener=null;popup.location=data.url;}else message('Permita pop-ups para abrir a agenda completa.');}catch(e){if(popup)popup.close();message(e.message);}});
    root.addEventListener('show.bs.offcanvas',()=>{state.dirty=false;state.appointment=null;state.slot=null;service.innerHTML='<option value="">Selecione o serviço</option>';service.disabled=true;professional.innerHTML='<option value="">Selecione o profissional</option>';professional.disabled=true;date.value='';date.disabled=true;slots.innerHTML='';el('schedulingReview').hidden=true;el('schedulingSuccess').hidden=true;loadState();});
    root.addEventListener('hide.bs.offcanvas',event=>{if(state.dirty&&!state.appointment&&!window.confirm('Descartar os dados deste agendamento?'))event.preventDefault();});
    loadState();
    function escapeHtml(value){const div=document.createElement('div');div.textContent=String(value??'');return div.innerHTML;} function escapeAttr(value){return escapeHtml(value).replace(/'/g,'&#39;');}
})();
</script>
@endpush
