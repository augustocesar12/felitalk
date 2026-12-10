<section id="groupBooking" class="ft-scheduling-step" hidden>
    <h6>Agendamento em grupo</h6>
    <div id="groupBookingStatus" role="status" aria-live="polite"></div>
    <div id="groupBookingRequests"></div>
    <label for="groupBookingRelationship">Preferência confirmada pelo cliente</label>
    <select id="groupBookingRelationship" class="form-control-erpro">
        <option value="independent">Horários independentes</option>
        <option value="consecutive">Em sequência</option>
        <option value="simultaneous">Simultâneos (um serviço por pessoa)</option>
    </select>
    <button type="button" id="groupBookingPlan" class="btn-outline-erpro">Consultar combinações</button>
    <div id="groupBookingOffers"></div>
    <button type="button" id="groupBookingReconcile" class="btn-outline-erpro" hidden>Consultar operação no ERPRO sem reservar</button>
    <label><input type="checkbox" id="groupBookingConsent"> O cliente confirmou a combinação escolhida e autorizou a reserva.</label>
    <button type="button" id="groupBookingConfirm" class="btn-primary-erpro" disabled>Registrar grupo confirmado</button>
    @if(data_get($conversation->organization->settings, 'services_automation.group_customer_confirmation_enabled') === true)
        <button type="button" id="groupBookingRelease" class="btn-outline-erpro mt-2" disabled>Enviar proposta e devolver à automação</button>
    @endif
</section>
@push('scripts')
<script>
(() => {
    const root = document.getElementById('groupBooking'); if (!root) return;
    const el = id => document.getElementById(id);
    const urls = {
        state: @json(route('conversations.scheduling.group-booking.state', $conversation)),
        plan: @json(route('conversations.scheduling.group-booking.plan', $conversation)),
        confirm: @json(route('conversations.scheduling.group-booking.confirm', $conversation)),
        release: @json(route('conversations.scheduling.group-booking.release', $conversation)),
        reconcile: @json(route('conversations.scheduling.group-booking.reconcile', $conversation)),
        link: @json(route('conversations.scheduling.group-beneficiaries.store', [$conversation, 'beneficiary' => '0-0'])),
        search: @json(route('conversations.scheduling.customers.search', $conversation)),
    };
    const csrf = @json(csrf_token());
    const requesterBeneficiaries = @json(data_get($conversation->organization->settings, 'services_automation.group_requester_beneficiaries_enabled') === true);
    let state = null, selected = null, busy = false;
    async function call(url, payload) {
        const response = await fetch(url, {credentials:'same-origin', method:payload?'POST':'GET',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},
            ...(payload?{body:JSON.stringify(payload)}:{})});
        const body = await response.json().catch(()=>({}));
        if(!response.ok) throw new Error(body.message || 'Não foi possível concluir esta operação.');
        return body.data;
    }
    function element(tag, text) { const node=document.createElement(tag);node.textContent=text;return node; }
    function status(text) { el('groupBookingStatus').textContent=text; }
    function toggle() { el('groupBookingConfirm').disabled=busy||!selected||!el('groupBookingConsent').checked||state?.status==='confirmed'; if(el('groupBookingRelease'))el('groupBookingRelease').disabled=busy||!selected||state?.status!=='awaiting_human'; }
    async function run(action) {
        if(busy)return;busy=true;toggle();el('groupBookingPlan').disabled=true;
        try{await action();}catch(error){status(error.message);}finally{busy=false;el('groupBookingPlan').disabled=state?.status!=='awaiting_human';toggle();}
    }
    function render() {
        root.hidden=false;
        el('groupBookingReconcile').hidden=state.status!=='booking_pending';
        const requests=el('groupBookingRequests');requests.replaceChildren();
        const offers=el('groupBookingOffers');offers.replaceChildren();
        selected=state.pending_offer_id||null;
        el('groupBookingRelationship').value=state.planning?.relationship||state.relationship||'independent';
        el('groupBookingConsent').checked=false;
        status(state.status==='confirmed'?'Reservas registradas. Consulte os IDs abaixo.':state.status==='booking_pending'?'Resultado pendente: concilie repetindo a mesma operação.':'Valide o solicitante e os vínculos dos beneficiários, depois consulte as combinações.');
        for(const entry of state.requests) {
            const section=element('div',''); section.className='mb-3 border rounded p-2';
            section.append(element('strong',entry.beneficiary.declared_name||entry.beneficiary.label));
            section.append(element('p',(entry.services||[]).map(s=>s.name).join(' + ')+' · '+(entry.date||'Data pendente')));
            section.append(element('p',entry.identity?.status==='operator_verified'?(entry.identity?.mode==='requester_beneficiary'?'Beneficiário do solicitante #':'Cadastro validado #')+entry.identity.customer_id:'Vínculo pendente'));
            if(state.status==='awaiting_human'){
                if(requesterBeneficiaries && entry.beneficiary.type!=='self' && entry.beneficiary.declared_name){
                    const linked=element('button','Usar como beneficiário do solicitante (sem novo cadastro)');
                    linked.type='button';linked.className='btn-outline-erpro d-block mb-2';
                    linked.onclick=()=>run(async()=>{
                        if(!window.confirm('Você conferiu o nome declarado e a autorização do solicitante para este atendimento?'))return;
                        const link=urls.link.replace(/0-0$/,encodeURIComponent(entry.id));
                        await call(link,{link_mode:'requester_beneficiary',expected_version:state.version,identity_confirmed:true});await load();
                    });
                    section.append(linked);
                }
                const search=element('input','');search.className='form-control-erpro';search.placeholder='Nome, telefone ou e-mail';search.setAttribute('aria-label','Pesquisar cadastro do beneficiário');
                const button=element('button','Pesquisar');button.type='button';button.className='btn-outline-erpro';
                const results=element('div','');section.append(search,button,results);
                button.onclick=()=>run(async()=>{
                    const url=new URL(urls.search,location.origin);url.searchParams.set('q',search.value.trim());
                    const customers=await call(url);results.replaceChildren();
                    for(const customer of customers||[]){
                        const choose=element('button','Vincular '+customer.name+' (#'+customer.id+')');choose.type='button';choose.className='btn-outline-erpro';
                        choose.onclick=()=>run(async()=>{
                            if(!window.confirm('Você conferiu a identidade e autorização deste beneficiário?'))return;
                            const link=urls.link.replace(/0-0$/,encodeURIComponent(entry.id));
                            await call(link,{customer_id:Number(customer.id),expected_version:state.version,identity_confirmed:true});await load();
                        });
                        results.append(choose);
                    }
                });
            }
            requests.append(section);
        }
        if(state.status==='awaiting_human'){
            if(state.planning?.limited)offers.append(element('p','Busca limitada: outras combinações podem existir.'));
            if(state.planning&&!state.planning.offers.length)offers.append(element('p','Nenhuma combinação encontrada nesta consulta.'));
            for(const offer of state.planning?.offers||[]){
                const choose=element('button',offer.items.map(i=>i.beneficiary+' · '+i.service_name+' · '+i.professional_name+' · '+new Date(i.starts_at).toLocaleString('pt-BR',{timeZone:@json($conversation->organization->timezone ?: 'America/Sao_Paulo')})+' · R$ '+i.expected_price).join('\n'));
                choose.type='button';choose.className='btn-outline-erpro d-block mb-2';choose.style.whiteSpace='pre-line';
                choose.onclick=()=>{selected=offer.id;el('groupBookingConsent').checked=false;for(const b of offers.querySelectorAll('button'))b.setAttribute('aria-pressed',String(b===choose));toggle();};
                offers.append(choose);
            }
        }
        for(const item of state.result||[])offers.append(element('p','Reserva #'+item.id+' · '+(item.beneficiary_name?item.beneficiary_name+' · ':'')+(item.status||'')));
        el('groupBookingPlan').disabled=state.status!=='awaiting_human'||busy;toggle();
    }
    async function load(){state=await call(urls.state);render();}
    el('groupBookingPlan').onclick=()=>run(async()=>{state=await call(urls.plan,{expected_version:state.version,relationship:el('groupBookingRelationship').value});render();});
    if(el('groupBookingRelease'))el('groupBookingRelease').onclick=()=>run(async()=>{
        if(!window.confirm('Você validou a identidade e autorização dos beneficiários? O cliente receberá uma proposta e deverá confirmar pelo WhatsApp. Nenhuma reserva será criada agora.'))return;
        await call(urls.release,{expected_version:state.version,offer_id:selected,identity_authorized:true});
        status('Proposta registrada para envio ao cliente; atendimento devolvido à automação.');
        selected=null;
        window.location.reload();
    });
    el('groupBookingReconcile').onclick=()=>run(async()=>{
        const result=await call(urls.reconcile,{expected_version:state.version});
        if(result.remote_state==='not_found'){status('Nenhuma operação localizada neste instante. Tentativa preservada; não crie outra reserva.');return;}
        await load();
    });
    el('groupBookingConsent').onchange=toggle;
    el('groupBookingConfirm').onclick=()=>run(async()=>{try{await call(urls.confirm,{expected_version:state.version,offer_id:selected,customer_confirmed:true});}finally{await load();}});
    document.getElementById('schedulingDrawer')?.addEventListener('show.bs.offcanvas',()=>{root.hidden=true;load().catch(()=>{});});
})();
</script>
@endpush
