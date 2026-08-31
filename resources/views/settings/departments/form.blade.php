@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Departamento' : 'Novo Departamento')

@section('content')
@php
    $paymentProducts = old('payment_products', isset($department) ? $department->paymentProducts->map(fn ($product) => [
        'name' => $product->name,
        'description' => $product->description,
        'amount' => \App\Support\BrazilianMoney::formatInput($product->amount),
        'requires_student_context' => $product->requires_student_context,
        'is_active' => $product->is_active,
        'sort_order' => $product->sort_order,
    ])->values()->all() : []);
    $paymentSettings = $department->payment_settings ?? [];
    $paymentEnvironment = old('payment_environment', $paymentSettings['environment'] ?? 'production');
    $pagBankPublicKey = $paymentSettings['card_public_key'] ?? null;
@endphp
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar departamento' : 'Novo departamento' }}</h1>
        <p>{{ $scopedDepartmentEditorAccess ? 'Atualize parametros operacionais do departamento, como horarios, SLA, descricao, exibicao nos menus e variaveis personalizadas.' : 'Defina a estrutura entre setores e como a hierarquia funciona na operacao.' }}</p>
    </div>
    <a href="{{ route('settings.departments.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form
        id="department-settings-form"
        method="POST"
        action="{{ $isEdit ? route('settings.departments.update', $department) : route('settings.departments.store') }}"
    >
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            @if($scopedDepartmentEditorAccess)
                <div class="col-12">
                    <div class="alert-erpro alert-info-erpro">
                        <i class="bi bi-info-circle"></i> Voce esta editando apenas os parametros operacionais deste departamento. Os campos estruturais permanecem bloqueados para o seu perfil.
                    </div>
                </div>
            @endif

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Configuracao estrutural</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Define a identidade e a estrutura interna do departamento. Esses campos sao restritos ao nivel global.
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $department->name) }}" required @disabled($scopedDepartmentEditorAccess)>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Slug</label>
                <input type="text" name="slug" class="form-control-erpro" value="{{ old('slug', $department->slug) }}" placeholder="Preenchimento automatico se deixar em branco" @disabled($scopedDepartmentEditorAccess)>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Hierarquia / area</label>
                <input type="text" name="hierarchy_name" class="form-control-erpro" value="{{ old('hierarchy_name', $department->hierarchy_name) }}" placeholder="Ex.: Operacoes, Academico, Diretoria" @disabled($scopedDepartmentEditorAccess)>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">E-mail do departamento</label>
                <input type="email" name="notification_email" class="form-control-erpro" value="{{ old('notification_email', $department->notification_email) }}" placeholder="Ex.: e232adm@cps.sp.gov.br" @disabled($scopedDepartmentEditorAccess)>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Usado para notificar solicitacoes internas e chamados encaminhados a este departamento.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Departamento pai</label>
                <select name="parent_department_id" class="form-control-erpro" @disabled($scopedDepartmentEditorAccess)>
                    <option value="">Sem departamento pai</option>
                    @foreach($parents as $parent)
                        <option value="{{ $parent->id }}" @selected((string) old('parent_department_id', $department->parent_department_id) === (string) $parent->id)>{{ $parent->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Ordem</label>
                <input type="number" name="sort_order" class="form-control-erpro" value="{{ old('sort_order', $department->sort_order ?? 0) }}" min="0" max="9999" @disabled($scopedDepartmentEditorAccess)>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Ativo</label>
                <select name="is_active" class="form-control-erpro" @disabled($scopedDepartmentEditorAccess)>
                    <option value="1" @selected((string) old('is_active', (int) $department->is_active) === '1')>Sim</option>
                    <option value="0" @selected((string) old('is_active', (int) $department->is_active) === '0')>Nao</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Aparece no menu do cliente</label>
                <select name="is_public_entry" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_public_entry', (int) ($department->is_public_entry ?? true)) === '1')>Sim, pode aparecer em menus e entrada automatica</option>
                    <option value="0" @selected((string) old('is_public_entry', (int) ($department->is_public_entry ?? true)) === '0')>Nao, so recebe por encaminhamento interno</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Use <strong>Nao</strong> para setores internos, como Direcao ou coordenacoes secundarias, que nao devem ser escolhidos diretamente pelo cliente.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Recebe atendimento interno direto</label>
                <select name="is_internal_entry" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_internal_entry', (int) ($department->is_internal_entry ?? false)) === '1')>Sim, pode aparecer no menu interno</option>
                    <option value="0" @selected((string) old('is_internal_entry', (int) ($department->is_internal_entry ?? false)) === '0')>Nao, so recebe por encaminhamento interno/manual</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Use <strong>Sim</strong> para setores como RH, TI ou coordenacoes internas que devem aparecer na triagem de colaboradores e professores.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Departamento do modulo de chamados</label>
                <select name="is_ticket_department" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_ticket_department', (int) ($department->is_ticket_department ?? false)) === '1')>Sim, este setor recebe chamados/tickets</option>
                    <option value="0" @selected((string) old('is_ticket_department', (int) ($department->is_ticket_department ?? false)) === '0')>Nao, este setor nao participa do modulo de tickets</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Ative para setores como TI, Suporte, Help Desk e Infraestrutura.
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Exibir nome do atendente nas mensagens</label>
                <select name="show_attendant_name_on_messages" class="form-control-erpro" @disabled($scopedDepartmentEditorAccess)>
                    <option value="1" @selected((string) old('show_attendant_name_on_messages', (int) ($department->show_attendant_name_on_messages ?? true)) === '1')>Sim, mostrar atendente e departamento</option>
                    <option value="0" @selected((string) old('show_attendant_name_on_messages', (int) ($department->show_attendant_name_on_messages ?? true)) === '0')>Nao, mostrar apenas o departamento</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Este e o padrao do setor. Cada atendente pode manter esse padrao ou sobrescrever no proprio cadastro.
                </div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Parametros operacionais</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Esses campos controlam o comportamento do setor no atendimento, incluindo mensagem inicial do departamento, descricao, horarios, SLA, exibicao nos menus e variaveis personalizadas. Eles podem ser ajustados por gestor ou responsavel do departamento.
                </div>
            </div>

            <div class="col-md-6" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Pagamento habilitado</label>
                <select name="payment_enabled" id="departmentPaymentEnabled" class="form-control-erpro">
                    <option value="1" @selected((string) old('payment_enabled', (int) ($department->payment_enabled ?? false)) === '1')>Sim, este departamento pode gerar cobrancas</option>
                    <option value="0" @selected((string) old('payment_enabled', (int) ($department->payment_enabled ?? false)) === '0')>Nao</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Use para eventos, inscricoes e departamentos que precisam cobrar por PIX.
                </div>
            </div>
            <div class="col-md-6" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Venda de mesas para eventos</label>
                <select name="event_table_sales_enabled" class="form-control-erpro">
                    <option value="1" @selected((string) old('event_table_sales_enabled', (int) ($department->event_table_sales_enabled ?? false)) === '1')>Sim, habilitar neste departamento</option>
                    <option value="0" @selected((string) old('event_table_sales_enabled', (int) ($department->event_table_sales_enabled ?? false)) === '0')>Não</option>
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Exige pagamento PIX habilitado e validado para concluir vendas.</div>
            </div>
            <div class="col-md-6" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Provider de pagamento</label>
                <div style="display:flex;gap:8px;align-items:center;">
                    <select name="payment_provider" id="departmentPaymentProvider" class="form-control-erpro">
                        <option value="">Selecione</option>
                        <option value="abacatepay" @selected(old('payment_provider', $department->payment_provider) === 'abacatepay')>Abacate Pay</option>
                        <option value="pagbank" @selected(old('payment_provider', $department->payment_provider) === 'pagbank')>PagBank</option>
                    </select>
                    @if($isEdit)
                        <button type="button" id="paymentProviderModalTrigger" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#paymentProviderModal">
                            <i class="bi bi-plug"></i> Configurar / testar
                        </button>
                    @endif
                </div>
                @if($isEdit && filled($department->payment_provider))
                    <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                        Status da integracao:
                        @if($department->paymentProviderIsValidated())
                            <strong style="color:#166534;">validada</strong>
                            @if(filled($department->payment_settings['validated_at'] ?? null))
                                em {{ \Illuminate\Support\Carbon::parse($department->payment_settings['validated_at'])->format('d/m/Y H:i') }}
                            @endif
                        @elseif(($department->payment_settings['last_test_status'] ?? null) === 'error')
                            <strong style="color:#991b1b;">falhou no ultimo teste</strong>
                        @else
                            <strong style="color:#92400e;">pendente de validacao</strong>
                        @endif
                    </div>
                @endif
            </div>
            <div class="col-md-4" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Valor padrao (R$)</label>
                <input type="text" name="payment_default_amount" class="form-control-erpro js-money-input" inputmode="decimal" value="{{ old('payment_default_amount', \App\Support\BrazilianMoney::formatInput($department->payment_settings['default_amount'] ?? null)) }}" placeholder="Ex.: 150,00">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">O sistema exibe em reais e salva internamente em centavos.</div>
            </div>
            <div class="col-md-8" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Descricao padrao da cobranca</label>
                <input type="text" name="payment_default_description" class="form-control-erpro" value="{{ old('payment_default_description', $department->payment_settings['default_description'] ?? null) }}" placeholder="Ex.: Inscricao evento ETEC 2026">
            </div>
            <div class="col-12" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <label class="form-label-erpro">Mensagem inicial da cobranca</label>
                <textarea name="payment_initial_message" rows="3" class="form-control-erpro" placeholder="Ex.: Bem-vindo ao setor de inscricoes. Confira abaixo os produtos disponiveis.">{{ old('payment_initial_message', $department->payment_settings['initial_message'] ?? null) }}</textarea>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Se preenchida, essa mensagem aparece antes das opcoes e dos produtos quando um novo atendimento entrar no departamento. Se ficar em branco, nao sera enviada.
                </div>
            </div>
            <div class="col-12" @if($scopedDepartmentEditorAccess) style="display:none;" @endif>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
                    <div>
                        <label class="form-label-erpro" style="margin-bottom:2px;">Produtos exibidos no submenu</label>
                        <div style="font-size:12px;color:#6b7280;">Cadastre os produtos que o cliente podera visualizar e selecionar ao entrar neste departamento.</div>
                    </div>
                    <button type="button" class="btn-outline-erpro" id="addPaymentProductButton">
                        <i class="bi bi-plus-lg"></i> Adicionar produto
                    </button>
                </div>
                <div id="paymentProductsContainer" style="display:grid;gap:12px;margin-top:12px;">
                    @forelse($paymentProducts as $index => $product)
                        <div class="payment-product-card erpro-card" data-product-index="{{ $index }}" style="padding:16px;">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label-erpro">Nome do produto</label>
                                    <input type="text" name="payment_products[{{ $index }}][name]" class="form-control-erpro" value="{{ $product['name'] ?? '' }}" placeholder="Ex.: Ingresso Festa Junina">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label-erpro">Descricao curta</label>
                                    <input type="text" name="payment_products[{{ $index }}][description]" class="form-control-erpro" value="{{ $product['description'] ?? '' }}" placeholder="Ex.: Entrada individual">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label-erpro">Valor (R$)</label>
                                    <input type="text" name="payment_products[{{ $index }}][amount]" class="form-control-erpro js-money-input" inputmode="decimal" value="{{ $product['amount'] ?? '' }}" placeholder="25,00">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label-erpro">Ordem</label>
                                    <input type="number" name="payment_products[{{ $index }}][sort_order]" class="form-control-erpro" min="0" value="{{ $product['sort_order'] ?? 0 }}">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label-erpro">Exige dados de aluno</label>
                                    <select name="payment_products[{{ $index }}][requires_student_context]" class="form-control-erpro">
                                        <option value="0" @selected(!($product['requires_student_context'] ?? false))>Nao</option>
                                        <option value="1" @selected(($product['requires_student_context'] ?? false))>Sim</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label-erpro">Ativo no menu</label>
                                    <select name="payment_products[{{ $index }}][is_active]" class="form-control-erpro">
                                        <option value="1" @selected(($product['is_active'] ?? true))>Sim</option>
                                        <option value="0" @selected(!($product['is_active'] ?? true))>Nao</option>
                                    </select>
                                </div>
                                <div class="col-md-4" style="display:flex;align-items:end;justify-content:flex-end;">
                                    <button type="button" class="btn-outline-erpro js-remove-payment-product">
                                        <i class="bi bi-trash"></i> Remover
                                    </button>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="payment-product-empty" style="font-size:12px;color:#94a3b8;padding:8px 0;">
                            Nenhum produto cadastrado ainda.
                        </div>
                    @endforelse
                </div>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Descricao</label>
                <textarea name="description" rows="3" class="form-control-erpro">{{ old('description', $department->description) }}</textarea>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Mensagem inicial do departamento</label>
                <textarea name="initial_message" rows="3" class="form-control-erpro" placeholder="Ex.: Bem-vindo ao departamento. Confira abaixo as orientacoes e opcoes disponiveis.">{{ old('initial_message', $department->initial_message) }}</textarea>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Se preenchida, essa mensagem sera enviada quando o atendimento entrar neste departamento. Ela e independente da mensagem inicial da cobranca.
                </div>
            </div>
            <div class="col-12">
                <label class="form-label-erpro">Variaveis personalizadas do departamento</label>
                <textarea name="custom_message_variables" rows="6" class="form-control-erpro" placeholder="secretaria_email = secretaria@escola.com&#10;mensagem_curta = Linha 1\nLinha 2&#10;mensagem_longa = &quot;&quot;&quot;&#10;Linha 1&#10;Linha 2&#10;Linha 3&#10;&quot;&quot;&quot;">{{ old('custom_message_variables', $department->custom_message_variables) }}</textarea>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Uma variavel por linha no formato <code>alias = valor</code>. Para quebrar linha dentro do valor, use <code>\n</code> ou um bloco multilinha com <code>"""</code>. Voce pode cadastrar como <code>alias</code>, <code>{alias}</code> ou <code>@{{alias}}</code>. Elas ficam disponiveis em templates e mensagens como <code>{secretaria_email}</code>, <code>@{{secretaria_email}}</code> e no chat como <code>/secretaria_email</code>.
                </div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">SLA e escalonamento</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Defina prazos para primeira resposta do departamento e do atendente responsavel. Esses dados alimentam os relatórios e a futura rotina de escalonamento automatizado.
                </div>
            </div>

            <div class="col-md-3">
                <label class="form-label-erpro">Primeira resposta do departamento</label>
                <input type="number" name="sla_department_first_response_minutes" class="form-control-erpro" value="{{ old('sla_department_first_response_minutes', $department->sla_department_first_response_minutes) }}" min="1" max="10080" placeholder="Ex.: 120">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Em minutos.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Avisar responsavel apos</label>
                <input type="number" name="sla_notify_responsible_after_minutes" class="form-control-erpro" value="{{ old('sla_notify_responsible_after_minutes', $department->sla_notify_responsible_after_minutes) }}" min="1" max="10080" placeholder="Ex.: 90">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Em minutos.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Avisar atendente apos</label>
                <input type="number" name="sla_notify_attendant_after_minutes" class="form-control-erpro" value="{{ old('sla_notify_attendant_after_minutes', $department->sla_notify_attendant_after_minutes) }}" min="1" max="10080" placeholder="Ex.: 60">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Em minutos.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">SLA do atendente</label>
                <div class="form-control-erpro" style="display:flex;align-items:center;min-height:42px;background:#f8fafc;color:#475569;">
                    Usa o mesmo prazo da primeira resposta do departamento.
                </div>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Regra unificada para evitar divergencia.</div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <h3 style="font-size:16px;margin:4px 0 0;">Horario do departamento</h3>
                <div style="font-size:12px;color:#6b7280;">
                    Defina quando esse departamento recebe atendimento e quando notificacoes por transferencia podem ser disparadas para os responsaveis dele.
                </div>
            </div>

            <div class="col-12">
                @foreach($weekDays as $day => $label)
                    @php
                        $row = $businessHours[$day] ?? ['is_closed' => false, 'intervals' => []];
                        $intervals = old("business_hours.$day.intervals", $row['intervals']);
                        if (empty($intervals)) {
                            $intervals = [['opens_at' => null, 'closes_at' => null]];
                        }
                    @endphp
                    <div class="erpro-card" style="padding:16px;margin-bottom:12px;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                            <div>
                                <strong style="display:block;font-size:15px;">{{ $label }}</strong>
                                <div style="font-size:12px;color:#6b7280;">Defina um ou mais intervalos de atendimento para este dia.</div>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;">
                                <input type="hidden" name="business_hours[{{ $day }}][is_closed]" value="0">
                                <label style="display:flex;align-items:center;gap:8px;font-size:14px;">
                                    <input type="checkbox" class="js-day-closed-toggle" name="business_hours[{{ $day }}][is_closed]" value="1" @checked(old("business_hours.$day.is_closed", $row['is_closed'] ? '1' : '0') === '1')>
                                    <span>Fechado neste dia</span>
                                </label>
                            </div>
                        </div>

                        <div class="js-day-intervals" data-day="{{ $day }}" style="margin-top:12px;">
                            @foreach($intervals as $index => $interval)
                                <div class="js-interval-row" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;">
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Abre</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][opens_at]" class="form-control-erpro" value="{{ $interval['opens_at'] ?? null }}">
                                    </div>
                                    <div style="min-width:180px;flex:1 1 180px;">
                                        <label class="form-label-erpro">Fecha</label>
                                        <input type="time" name="business_hours[{{ $day }}][intervals][{{ $index }}][closes_at]" class="form-control-erpro" value="{{ $interval['closes_at'] ?? null }}">
                                    </div>
                                    <button type="button" class="btn-outline-erpro js-remove-interval" style="padding:9px 12px;">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            @endforeach
                        </div>

                        <button type="button" class="btn-outline-erpro js-add-interval" data-day="{{ $day }}" style="margin-top:4px;">
                            <i class="bi bi-plus-lg"></i> Adicionar intervalo
                        </button>
                    </div>
                @endforeach
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.departments.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>

@if($isEdit && ! $scopedDepartmentEditorAccess)
    <div class="modal fade" id="paymentProviderModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content" style="border-radius:12px;border:1px solid #e9ecf0;">
                <div class="modal-header">
                    <h5 class="modal-title" style="font-size:16px;font-weight:700;">Configurar provider de pagamento</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <div class="alert-erpro alert-info-erpro" style="margin-bottom:16px;">
                        <i class="bi bi-info-circle"></i> Salve o departamento apos ajustar as credenciais. O teste usa os dados ja salvos.
                    </div>
                    @if($department->payment_provider === 'pagbank')
                        @php
                            $pagBankConnected = ($paymentSettings['connect_status'] ?? null) === 'connected';
                        @endphp
                        <div style="padding:14px;border:1px solid {{ $pagBankConnected ? '#86efac' : '#cbd5e1' }};border-radius:10px;background:{{ $pagBankConnected ? '#f0fdf4' : '#f8fafc' }};margin-bottom:16px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
                                <div>
                                    <strong>PagBank Connect</strong>
                                    <div style="font-size:12px;color:#64748b;margin-top:3px;">
                                        @if($pagBankConnected)
                                            Conta conectada{{ filled($paymentSettings['connect_account_id'] ?? null) ? ' · Conta '.$paymentSettings['connect_account_id'] : '' }}.
                                            As cobranças usam o token desta conta e a renovação é automática.
                                        @else
                                            Conecte a conta recebedora sem copiar tokens manualmente.
                                        @endif
                                    </div>
                                </div>
                                <div style="display:flex;gap:8px;align-items:center;">
                                    @if($pagBankConnected)
                                        <span style="color:#166534;font-weight:700;font-size:13px;">Conectada</span>
                                        <form method="POST" action="{{ route('settings.departments.pagbank-connect.disconnect', $department) }}" data-swal-confirm="true" data-swal-title="Desconectar conta PagBank?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-outline-erpro">Desconectar</button>
                                        </form>
                                    @elseif($pagBankConnectConfigured)
                                        <a href="{{ route('settings.departments.pagbank-connect.redirect', $department) }}" class="btn-primary-erpro">
                                            <i class="bi bi-box-arrow-up-right"></i> Conectar conta PagBank
                                        </a>
                                    @else
                                        <span style="color:#991b1b;font-size:12px;font-weight:700;">Credenciais Connect não configuradas no servidor</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label-erpro">Ambiente</label>
                            <select name="payment_environment" id="paymentProviderEnvironment" form="department-settings-form" class="form-control-erpro">
                                <option value="production" @selected($paymentEnvironment === 'production')>Producao</option>
                                <option value="sandbox" @selected($paymentEnvironment === 'sandbox')>Sandbox</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Base URL</label>
                            <input type="url" name="payment_base_url" id="paymentProviderBaseUrl" form="department-settings-form" class="form-control-erpro" value="{{ old('payment_base_url', $department->payment_settings['base_url'] ?? ($department->payment_provider === 'pagbank' ? config('services.pagbank.base_url') : config('services.abacatepay.base_url'))) }}" placeholder="https://api.abacatepay.com/v2">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label-erpro">Expiracao do PIX (segundos)</label>
                            <input type="number" name="payment_expires_in" form="department-settings-form" class="form-control-erpro" min="300" max="86400" value="{{ old('payment_expires_in', $department->payment_settings['expires_in'] ?? 3600) }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro" id="paymentApiKeyLabel">Token / API key</label>
                            <input type="password" name="payment_api_key" id="paymentApiKeyInput" form="department-settings-form" class="form-control-erpro" value="{{ old('payment_api_key') }}" data-saved-placeholder="{{ filled($department->payment_settings['api_key'] ?? null) ? 'Credencial salva. Preencha apenas para trocar.' : '' }}" placeholder="{{ filled($department->payment_settings['api_key'] ?? null) ? 'Credencial salva. Preencha apenas para trocar.' : 'Informe o token ou a API key do provider' }}">
                            @if($department->payment_provider === 'pagbank')
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Campo legado para integração direta. Quando o Connect estiver ativo, o token autorizado da conta terá prioridade.</div>
                            @endif
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Webhook secret</label>
                            <input type="text" name="payment_webhook_secret" form="department-settings-form" class="form-control-erpro" value="{{ old('payment_webhook_secret') }}" placeholder="{{ filled($department->payment_settings['webhook_secret'] ?? null) ? 'Secret salvo. Preencha apenas para trocar.' : 'Segredo configurado no provider' }}">
                            <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                No PagBank, este secret pode ser usado como parametro de seguranca na URL do webhook.
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">PIX habilitado</label>
                            <select name="payment_pix_enabled" form="department-settings-form" class="form-control-erpro">
                                <option value="1" @selected((string) old('payment_pix_enabled', (int) ($paymentSettings['pix_enabled'] ?? true)) === '1')>Sim</option>
                                <option value="0" @selected((string) old('payment_pix_enabled', (int) ($paymentSettings['pix_enabled'] ?? true)) === '0')>Nao</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">Cartao habilitado</label>
                            <select name="payment_credit_card_enabled" id="paymentCreditCardEnabled" form="department-settings-form" class="form-control-erpro">
                                <option value="1" @selected((string) old('payment_credit_card_enabled', (int) ($paymentSettings['credit_card_enabled'] ?? false)) === '1')>Sim</option>
                                <option value="0" @selected((string) old('payment_credit_card_enabled', (int) ($paymentSettings['credit_card_enabled'] ?? false)) === '0')>Nao</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">Captura automatica do cartao</label>
                            <select name="payment_credit_card_capture" form="department-settings-form" class="form-control-erpro">
                                <option value="1" @selected((string) old('payment_credit_card_capture', (int) ($paymentSettings['credit_card_capture'] ?? true)) === '1')>Sim</option>
                                <option value="0" @selected((string) old('payment_credit_card_capture', (int) ($paymentSettings['credit_card_capture'] ?? true)) === '0')>Nao</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">Parcelas maximas</label>
                            <input type="number" name="payment_credit_card_installments_max" form="department-settings-form" class="form-control-erpro" min="1" max="12" value="{{ old('payment_credit_card_installments_max', $paymentSettings['credit_card_installments_max'] ?? 1) }}">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label-erpro">Soft descriptor do cartao</label>
                            <input type="text" name="payment_credit_card_soft_descriptor" form="department-settings-form" class="form-control-erpro" maxlength="22" value="{{ old('payment_credit_card_soft_descriptor', $paymentSettings['credit_card_soft_descriptor'] ?? null) }}" placeholder="Ex.: ETECOLIMPIA">
                            <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                Usado na fatura quando o PagBank aceitar esse identificador. Recomendado manter entre 5 e 13 caracteres.
                            </div>
                        </div>
                    </div>
                    <div id="pagbankCardTestBlock" style="margin-top:20px;display:{{ old('payment_provider', $department->payment_provider) === 'pagbank' ? 'block' : 'none' }};">
                        <hr style="margin:0 0 16px;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                            <div>
                                <h6 style="margin:0;font-size:15px;font-weight:700;">Teste de cartao de credito</h6>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    O cartao e criptografado no navegador antes do envio. Use preferencialmente no sandbox do PagBank.
                                </div>
                            </div>
                            @if(filled($pagBankPublicKey))
                                <span style="font-size:12px;color:#166534;">Chave publica carregada</span>
                            @else
                                <span style="font-size:12px;color:#92400e;">Teste a comunicacao para carregar a chave publica</span>
                            @endif
                        </div>
                        <div class="row g-3" style="margin-top:4px;">
                            <div class="col-md-4">
                                <label class="form-label-erpro">Nome do comprador</label>
                                <input type="text" name="card_test_payer_name" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_payer_name', 'Comprador Teste') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">E-mail do comprador</label>
                                <input type="email" name="card_test_payer_email" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_payer_email', 'comprador.teste@exemplo.com') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Telefone do comprador</label>
                                <input type="text" name="card_test_payer_phone" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_payer_phone', '17999998888') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">CPF do comprador</label>
                                <input type="text" name="card_test_payer_tax_id" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_payer_tax_id', '12345678909') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Nome do portador</label>
                                <input type="text" name="card_test_holder_name" id="cardTestHolderName" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_holder_name', 'Comprador Teste') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">CPF do portador</label>
                                <input type="text" name="card_test_holder_tax_id" id="cardTestHolderTaxId" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_holder_tax_id', '12345678909') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Valor do teste (R$)</label>
                                <input type="text" name="card_test_amount" form="payment-provider-card-test-form" class="form-control-erpro js-money-input" inputmode="decimal" value="{{ old('card_test_amount', \App\Support\BrazilianMoney::formatInput($paymentSettings['default_amount'] ?? 100)) }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Parcelas</label>
                                <input type="number" name="card_test_installments" form="payment-provider-card-test-form" class="form-control-erpro" min="1" max="12" value="{{ old('card_test_installments', 1) }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Descricao</label>
                                <input type="text" name="card_test_description" form="payment-provider-card-test-form" class="form-control-erpro" value="{{ old('card_test_description', $paymentSettings['default_description'] ?? 'Teste cartao PagBank') }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Numero do cartao</label>
                                <input type="text" id="cardTestNumber" class="form-control-erpro" placeholder="4111111111111111" autocomplete="off">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label-erpro">Mes</label>
                                <input type="text" id="cardTestExpMonth" class="form-control-erpro" placeholder="12" autocomplete="off">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label-erpro">Ano</label>
                                <input type="text" id="cardTestExpYear" class="form-control-erpro" placeholder="2030" autocomplete="off">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label-erpro">CVV</label>
                                <input type="text" id="cardTestCvv" class="form-control-erpro" placeholder="123" autocomplete="off">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer" style="border-top:1px solid #e9ecf0;">
                    <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Fechar</button>
                    <button type="submit" form="department-settings-form" class="btn-primary-erpro">
                        <i class="bi bi-check2"></i> Salvar integracao
                    </button>
                    <form method="POST" action="{{ route('settings.departments.test-payment-provider', $department) }}" id="payment-provider-test-form">
                        @csrf
                        <button type="submit" class="btn-outline-erpro">
                            <i class="bi bi-broadcast"></i> Testar comunicacao
                        </button>
                    </form>
                    <form method="POST" action="{{ route('settings.departments.test-payment-card', $department) }}" id="payment-provider-card-test-form">
                        @csrf
                        <input type="hidden" name="card_test_encrypted" id="cardTestEncryptedInput" value="{{ old('card_test_encrypted') }}">
                        <button type="submit" class="btn-outline-erpro" id="paymentProviderCardTestButton">
                            <i class="bi bi-credit-card"></i> Testar cartao
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endif
@endsection

@push('scripts')
@if($isEdit && ! $scopedDepartmentEditorAccess)
    <script src="{{ config('services.pagbank.sdk_url') }}"></script>
@endif
<script>
    function refreshPaymentProductEmptyState() {
        const container = document.getElementById('paymentProductsContainer');
        if (!container) return;

        const cards = container.querySelectorAll('.payment-product-card');
        const emptyState = container.querySelector('.payment-product-empty');

        if (cards.length === 0 && !emptyState) {
            const node = document.createElement('div');
            node.className = 'payment-product-empty';
            node.style.cssText = 'font-size:12px;color:#94a3b8;padding:8px 0;';
            node.textContent = 'Nenhum produto cadastrado ainda.';
            container.appendChild(node);
        }

        if (cards.length > 0 && emptyState) {
            emptyState.remove();
        }
    }

    function bindPaymentProductActions(scope = document) {
        scope.querySelectorAll('.js-remove-payment-product').forEach((button) => {
            if (button.dataset.bound === '1') return;
            button.dataset.bound = '1';

            button.addEventListener('click', function () {
                const card = this.closest('.payment-product-card');
                card?.remove();
                refreshPaymentProductEmptyState();
            });
        });

        bindMoneyInputs(scope);
    }

    function normalizeMoneyInput(value) {
        const digits = String(value || '').replace(/\D/g, '');
        if (!digits) return '';

        const cents = digits.padStart(3, '0');
        const integerPart = cents.slice(0, -2).replace(/^0+(?=\d)/, '') || '0';
        const decimalPart = cents.slice(-2);

        return `${integerPart},${decimalPart}`;
    }

    function bindMoneyInputs(scope = document) {
        scope.querySelectorAll('.js-money-input').forEach((input) => {
            if (input.dataset.boundMoney === '1') return;
            input.dataset.boundMoney = '1';

            input.addEventListener('input', function () {
                this.value = normalizeMoneyInput(this.value);
            });

            input.addEventListener('blur', function () {
                this.value = normalizeMoneyInput(this.value);
            });
        });
    }

    function bindDepartmentIntervalActions() {
        document.querySelectorAll('.js-add-interval').forEach((button) => {
            button.addEventListener('click', function () {
                const day = this.dataset.day;
                const container = document.querySelector(`.js-day-intervals[data-day="${day}"]`);
                if (!container) return;

                const index = container.querySelectorAll('.js-interval-row').length;
                const wrapper = document.createElement('div');
                wrapper.className = 'js-interval-row';
                wrapper.style.cssText = 'display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:10px;';
                wrapper.innerHTML = `
                    <div style="min-width:180px;flex:1 1 180px;">
                        <label class="form-label-erpro">Abre</label>
                        <input type="time" name="business_hours[${day}][intervals][${index}][opens_at]" class="form-control-erpro">
                    </div>
                    <div style="min-width:180px;flex:1 1 180px;">
                        <label class="form-label-erpro">Fecha</label>
                        <input type="time" name="business_hours[${day}][intervals][${index}][closes_at]" class="form-control-erpro">
                    </div>
                    <button type="button" class="btn-outline-erpro js-remove-interval" style="padding:9px 12px;">
                        <i class="bi bi-trash"></i>
                    </button>
                `;
                container.appendChild(wrapper);
                bindDepartmentRemoveButtons(wrapper);
            });
        });

        document.querySelectorAll('.js-day-closed-toggle').forEach((toggle) => {
            const dayCard = toggle.closest('.erpro-card');
            const intervals = dayCard?.querySelector('.js-day-intervals');
            const addButton = dayCard?.querySelector('.js-add-interval');

            const refresh = () => {
                const disabled = toggle.checked;
                intervals?.querySelectorAll('input[type="time"]').forEach((input) => input.disabled = disabled);
                if (addButton) addButton.disabled = disabled;
            };

            toggle.addEventListener('change', refresh);
            refresh();
        });
    }

    function bindDepartmentRemoveButtons(scope = document) {
        scope.querySelectorAll('.js-remove-interval').forEach((button) => {
            if (button.dataset.bound === '1') return;
            button.dataset.bound = '1';

            button.addEventListener('click', function () {
                const container = this.closest('.js-day-intervals');
                const row = this.closest('.js-interval-row');
                if (!container || !row) return;

                if (container.querySelectorAll('.js-interval-row').length === 1) {
                    row.querySelectorAll('input').forEach((input) => input.value = '');
                    return;
                }

                row.remove();
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindDepartmentIntervalActions();
        bindDepartmentRemoveButtons();
        bindMoneyInputs();
        bindPaymentProductActions();
        refreshPaymentProductEmptyState();

        const paymentEnabled = document.getElementById('departmentPaymentEnabled');
        const paymentProvider = document.getElementById('departmentPaymentProvider');
        const paymentModalTrigger = document.getElementById('paymentProviderModalTrigger');
        const paymentProviderEnvironment = document.getElementById('paymentProviderEnvironment');
        const paymentProviderBaseUrl = document.getElementById('paymentProviderBaseUrl');
        const paymentApiKeyLabel = document.getElementById('paymentApiKeyLabel');
        const paymentApiKeyInput = document.getElementById('paymentApiKeyInput');
        const paymentCreditCardEnabled = document.getElementById('paymentCreditCardEnabled');
        const pagbankCardTestBlock = document.getElementById('pagbankCardTestBlock');
        const paymentProviderCardTestForm = document.getElementById('payment-provider-card-test-form');
        const paymentProviderCardTestButton = document.getElementById('paymentProviderCardTestButton');
        const cardTestEncryptedInput = document.getElementById('cardTestEncryptedInput');
        const cardTestHolderName = document.getElementById('cardTestHolderName');
        const cardTestHolderTaxId = document.getElementById('cardTestHolderTaxId');
        const cardTestNumber = document.getElementById('cardTestNumber');
        const cardTestExpMonth = document.getElementById('cardTestExpMonth');
        const cardTestExpYear = document.getElementById('cardTestExpYear');
        const cardTestCvv = document.getElementById('cardTestCvv');
        const pagBankPublicKey = @json($pagBankPublicKey);
        const addPaymentProductButton = document.getElementById('addPaymentProductButton');
        const paymentProductsContainer = document.getElementById('paymentProductsContainer');
        let lastSelectedProvider = paymentProvider?.value || '';
        const providerDefaults = {
            abacatepay: {
                baseUrls: {
                    production: @json(config('services.abacatepay.base_url')),
                    sandbox: @json(config('services.abacatepay.base_url')),
                },
                keyLabel: 'API key',
                keyPlaceholder: 'Informe a API key do provider',
                basePlaceholder: 'https://api.abacatepay.com/v2',
            },
            pagbank: {
                baseUrls: {
                    production: @json(config('services.pagbank.base_url')),
                    sandbox: @json(config('services.pagbank.sandbox_base_url')),
                },
                keyLabel: 'Token PagBank',
                keyPlaceholder: 'Informe o token de producao ou sandbox do PagBank',
                basePlaceholder: 'https://api.pagseguro.com',
            },
        };

        const refreshPaymentControls = () => {
            const enabled = paymentEnabled ? paymentEnabled.value === '1' : false;
            const selectedProvider = paymentProvider?.value || '';
            const environment = paymentProviderEnvironment?.value || 'production';
            const previousProvider = lastSelectedProvider;

            if (paymentProvider) {
                paymentProvider.disabled = !enabled;
            }

            if (paymentModalTrigger) {
                paymentModalTrigger.disabled = !enabled || !paymentProvider?.value;
            }

            if (paymentProviderBaseUrl && selectedProvider && providerDefaults[selectedProvider]) {
                paymentProviderBaseUrl.placeholder = providerDefaults[selectedProvider].basePlaceholder;

                const providerChanged = previousProvider !== '' && previousProvider !== selectedProvider;
                const shouldReplaceBaseUrl = providerChanged
                    || !paymentProviderBaseUrl.value
                    || paymentProviderBaseUrl.dataset.autoManaged === '1';

                if (shouldReplaceBaseUrl) {
                    paymentProviderBaseUrl.value = providerDefaults[selectedProvider].baseUrls?.[environment] || providerDefaults[selectedProvider].baseUrls?.production || '';
                    paymentProviderBaseUrl.dataset.autoManaged = '1';
                }
            }

            if (paymentApiKeyLabel && selectedProvider && providerDefaults[selectedProvider]) {
                paymentApiKeyLabel.textContent = providerDefaults[selectedProvider].keyLabel;
            }

            if (paymentApiKeyInput && selectedProvider && providerDefaults[selectedProvider] && !paymentApiKeyInput.value) {
                paymentApiKeyInput.placeholder = paymentApiKeyInput.dataset.savedPlaceholder || providerDefaults[selectedProvider].keyPlaceholder;
            }

            if (pagbankCardTestBlock) {
                const showCardTest = enabled && selectedProvider === 'pagbank' && paymentCreditCardEnabled?.value === '1';
                pagbankCardTestBlock.style.display = showCardTest ? 'block' : 'none';
                if (paymentProviderCardTestButton) {
                    paymentProviderCardTestButton.disabled = !showCardTest;
                }
            }

            lastSelectedProvider = selectedProvider;
        };

        const bindPaymentSelectChange = (element) => {
            if (!element) return;

            if (window.jQuery) {
                jQuery(element).on('change select2:select select2:clear', refreshPaymentControls);
                return;
            }

            element.addEventListener('change', refreshPaymentControls);
        };

        bindPaymentSelectChange(paymentEnabled);
        bindPaymentSelectChange(paymentProvider);
        bindPaymentSelectChange(paymentProviderEnvironment);
        paymentProviderBaseUrl?.addEventListener('input', function () {
            this.dataset.autoManaged = '0';
        });
        paymentCreditCardEnabled?.addEventListener('change', refreshPaymentControls);
        refreshPaymentControls();

        addPaymentProductButton?.addEventListener('click', function () {
            if (!paymentProductsContainer) return;

            const index = paymentProductsContainer.querySelectorAll('.payment-product-card').length;
            const wrapper = document.createElement('div');
            wrapper.className = 'payment-product-card erpro-card';
            wrapper.dataset.productIndex = index;
            wrapper.style.cssText = 'padding:16px;';
            wrapper.innerHTML = `
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label-erpro">Nome do produto</label>
                        <input type="text" name="payment_products[${index}][name]" class="form-control-erpro" placeholder="Ex.: Ingresso Festa Junina">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-erpro">Descricao curta</label>
                        <input type="text" name="payment_products[${index}][description]" class="form-control-erpro" placeholder="Ex.: Entrada individual">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label-erpro">Valor (R$)</label>
                        <input type="text" name="payment_products[${index}][amount]" class="form-control-erpro js-money-input" inputmode="decimal" placeholder="25,00">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label-erpro">Ordem</label>
                        <input type="number" name="payment_products[${index}][sort_order]" class="form-control-erpro" min="0" value="${index}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-erpro">Exige dados de aluno</label>
                        <select name="payment_products[${index}][requires_student_context]" class="form-control-erpro">
                            <option value="0" selected>Nao</option>
                            <option value="1">Sim</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-erpro">Ativo no menu</label>
                        <select name="payment_products[${index}][is_active]" class="form-control-erpro">
                            <option value="1" selected>Sim</option>
                            <option value="0">Nao</option>
                        </select>
                    </div>
                    <div class="col-md-4" style="display:flex;align-items:end;justify-content:flex-end;">
                        <button type="button" class="btn-outline-erpro js-remove-payment-product">
                            <i class="bi bi-trash"></i> Remover
                        </button>
                    </div>
                </div>
            `;
            paymentProductsContainer.appendChild(wrapper);
            bindPaymentProductActions(wrapper);
            refreshPaymentProductEmptyState();
        });

        paymentProviderCardTestForm?.addEventListener('submit', function (event) {
            if ((paymentProvider?.value || '') !== 'pagbank') {
                event.preventDefault();
                window.alert('O teste de cartao esta disponivel apenas para o provider PagBank.');
                return;
            }

            if (!pagBankPublicKey) {
                event.preventDefault();
                window.alert('Teste a comunicacao com o PagBank para carregar a chave publica antes de validar o cartao.');
                return;
            }

            if (!window.PagSeguro || typeof window.PagSeguro.encryptCard !== 'function') {
                event.preventDefault();
                window.alert('Nao foi possivel carregar o SDK do PagBank para criptografar o cartao.');
                return;
            }

            event.preventDefault();

            const cardData = {
                publicKey: pagBankPublicKey,
                holder: cardTestHolderName?.value || '',
                number: cardTestNumber?.value || '',
                expMonth: cardTestExpMonth?.value || '',
                expYear: cardTestExpYear?.value || '',
                securityCode: cardTestCvv?.value || '',
            };

            const encrypted = window.PagSeguro.encryptCard(cardData);

            if (!encrypted || encrypted.hasErrors) {
                const errorMessage = (encrypted?.errors || [])
                    .map((item) => item?.message || item?.description || 'Erro ao criptografar cartao.')
                    .join('\n');
                window.alert(errorMessage || 'Nao foi possivel criptografar o cartao para o teste.');
                return;
            }

            if (cardTestEncryptedInput) {
                cardTestEncryptedInput.value = encrypted.encryptedCard;
            }

            if (cardTestNumber) cardTestNumber.value = '';
            if (cardTestExpMonth) cardTestExpMonth.value = '';
            if (cardTestExpYear) cardTestExpYear.value = '';
            if (cardTestCvv) cardTestCvv.value = '';

            this.submit();
        });
    });
</script>
@endpush
