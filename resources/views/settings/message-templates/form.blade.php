@extends('layouts.painel')
@section('title', $isEdit ? 'Editar template' : 'Novo template')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar template' : 'Novo template' }}</h1>
        <p>
            @if($limitedDepartmentManagerAccess)
                Cadastre templates manuais do seu departamento usando variaveis como <code>@{{contact_name}}</code> e <code>@{{department_name}}</code>.
            @else
                Use variaveis como <code>@{{contact_name}}</code>, <code>@{{department_name}}</code>, <code>@{{user_name}}</code>, <code>@{{reset_url}}</code> e <code>@{{portal_url}}</code>.
            @endif
        </p>
    </div>
    <a href="{{ route('settings.message-templates.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form id="message-template-form" method="POST" action="{{ $isEdit ? route('settings.message-templates.update', $template) : route('settings.message-templates.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="row g-3">
            <div class="col-md-8">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $template->name) }}" required>
            </div>
            <div class="col-md-4">
                <label class="form-label-erpro">Canal</label>
                @if($limitedDepartmentManagerAccess)
                    <input type="hidden" name="channel" value="{{ \App\Models\MessageTemplate::CHANNEL_WHATSAPP }}">
                    <div class="form-control-erpro" style="display:flex;align-items:center;min-height:42px;background:#f8fafc;color:#475569;">
                        WhatsApp
                    </div>
                @else
                    <select name="channel" class="form-control-erpro" required>
                        @foreach(\App\Models\MessageTemplate::channelOptions() as $value => $label)
                            <option value="{{ $value }}" @selected(old('channel', $template->channel) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Departamento</label>
                <select name="department_id" class="form-control-erpro">
                    <option value="">Template geral da organizacao</option>
                    @foreach($departmentOptions as $department)
                        <option value="{{ $department->id }}" @selected((string) old('department_id', $template->department_id) === (string) $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Templates de departamento aparecem no chat apenas para atendimentos do setor selecionado.
                </div>
            </div>
            @if(! $limitedDepartmentManagerAccess)
                <div class="col-md-6">
                    <label class="form-label-erpro">Chave de sistema</label>
                    <select name="system_key" class="form-control-erpro">
                        <option value="">Sem vinculo automatico</option>
                        @foreach($systemTemplates as $key => $systemTemplate)
                            <option value="{{ $key }}" @selected(old('system_key', $template->system_key) === $key)>
                                {{ $key }} - {{ $systemTemplate['name'] }}
                            </option>
                        @endforeach
                    </select>
                    <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                        Quando preenchida, essa chave vincula o template ao envio automatico correspondente.
                    </div>
                </div>
            @else
                <input type="hidden" name="system_key" value="">
            @endif
            <div class="col-md-3">
                <label class="form-label-erpro">Categoria</label>
                <input type="text" name="category" class="form-control-erpro" value="{{ old('category', $template->category) }}">
            </div>
            <div class="col-md-3">
                <label class="form-label-erpro">Ordem</label>
                <input type="number" name="sort_order" min="0" class="form-control-erpro" value="{{ old('sort_order', $template->sort_order ?? 100) }}">
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Status</label>
                <select name="is_active" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_active', (int) $template->is_active) === '1')>Ativo</option>
                    <option value="0" @selected((string) old('is_active', (int) $template->is_active) === '0')>Inativo</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Assunto (somente e-mail)</label>
                <input type="text" name="subject" class="form-control-erpro" value="{{ old('subject', $template->subject) }}">
            </div>
            @if($limitedDepartmentManagerAccess)
                <div class="col-12">
                    <div class="alert-erpro alert-info-erpro">
                        <i class="bi bi-info-circle"></i> Como gestor do departamento, voce pode cadastrar templates manuais do seu proprio setor.
                    </div>
                </div>
            @endif
            <div class="col-12">
                <label class="form-label-erpro">Corpo do template</label>
                <textarea name="body" rows="14" class="form-control-erpro" required>{{ old('body', $template->body) }}</textarea>
                <div style="font-size:12px;color:#6b7280;margin-top:6px;">
                    Para e-mail, HTML simples e permitido. Para WhatsApp, use texto com quebras de linha.
                </div>
            </div>
            <div class="col-md-6">
                <div style="border:1px dashed #cbd5e1;background:#f8fafc;border-radius:14px;padding:14px;font-size:12.5px;color:#475569;line-height:1.7;">
                    <strong style="display:block;color:#0f172a;margin-bottom:6px;">Formatacao no WhatsApp</strong>
                    <div><code>*texto*</code> deixa em <strong>negrito</strong>.</div>
                    <div><code>_texto_</code> deixa em <em>italico</em>.</div>
                    <div><code>~texto~</code> deixa riscado.</div>
                    <div><code>```texto```</code> usa fonte monoespacada.</div>
                </div>
            </div>
            <div class="col-md-6">
                <div style="border:1px dashed #bfdbfe;background:#eff6ff;border-radius:14px;padding:14px;font-size:12.5px;color:#1e40af;line-height:1.7;">
                    <strong style="display:block;color:#1e3a8a;margin-bottom:6px;">Padrao dos e-mails</strong>
                    O corpo do template entra dentro de um layout visual unico com cabecalho, card branco e rodape. Para destacar informacoes no e-mail, use HTML simples como <code>&lt;strong&gt;texto&lt;/strong&gt;</code>, <code>&lt;p&gt;</code>, <code>&lt;ul&gt;</code> e links.
                </div>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.message-templates.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="button" class="btn-primary-erpro" id="review-template-button">
                <i class="bi bi-eye"></i> Revisar e salvar
            </button>
        </div>
    </form>
</div>

<div class="modal fade" id="templateReviewModal" tabindex="-1" aria-labelledby="templateReviewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content" style="border-radius:18px;">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="templateReviewModalLabel">Revisar template antes de salvar</h5>
                    <div style="font-size:12px;color:#64748b;">Confira canal, chave, assunto e corpo para evitar disparos com variaveis incorretas.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="detail-row"><span>Nome</span><span id="review-template-name">-</span></div>
                        <div class="detail-row"><span>Canal</span><span id="review-template-channel">-</span></div>
                    </div>
                    <div class="col-md-6">
                        <div class="detail-row"><span>Chave</span><span id="review-template-key">-</span></div>
                        <div class="detail-row"><span>Status</span><span id="review-template-status">-</span></div>
                    </div>
                    <div class="col-12">
                        <label class="form-label-erpro">Assunto</label>
                        <div id="review-template-subject" style="border:1px solid #e5e7eb;border-radius:12px;padding:12px;background:#f8fafc;min-height:42px;">-</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label-erpro">Pre-visualizacao do corpo</label>
                        <pre id="review-template-body-text" style="white-space:pre-wrap;border:1px solid #e5e7eb;border-radius:12px;padding:14px;background:#0f172a;color:#e5e7eb;min-height:180px;font-family:'DM Mono',monospace;font-size:12.5px;"></pre>
                        <iframe id="review-template-body-html" title="Pre-visualizacao do e-mail" sandbox style="display:none;width:100%;height:320px;border:1px solid #e5e7eb;border-radius:12px;background:#fff;"></iframe>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Voltar e editar</button>
                <button type="button" class="btn-primary-erpro" id="confirm-template-save">
                    <i class="bi bi-check2"></i> Confirmar salvamento
                </button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('message-template-form');
        const reviewButton = document.getElementById('review-template-button');
        const confirmButton = document.getElementById('confirm-template-save');
        const modalElement = document.getElementById('templateReviewModal');
        const modal = modalElement ? new bootstrap.Modal(modalElement) : null;

        function field(name) {
            return form?.querySelector(`[name="${name}"]`);
        }

        function selectedText(select) {
            return select?.selectedOptions?.[0]?.textContent?.trim() || '-';
        }

        function setText(id, value) {
            const element = document.getElementById(id);
            if (element) element.textContent = value || '-';
        }

        reviewButton?.addEventListener('click', function () {
            if (!form.reportValidity()) {
                return;
            }

            const channel = field('channel')?.value || 'whatsapp';
            const subject = field('subject')?.value || '-';
            const body = field('body')?.value || '';
            const bodyText = document.getElementById('review-template-body-text');
            const bodyHtml = document.getElementById('review-template-body-html');

            setText('review-template-name', field('name')?.value);
            setText('review-template-channel', selectedText(field('channel')));
            setText('review-template-key', selectedText(field('system_key')));
            setText('review-template-status', selectedText(field('is_active')));
            setText('review-template-subject', subject);

            if (channel === 'email') {
                bodyText.style.display = 'none';
                bodyHtml.style.display = 'block';
                bodyHtml.srcdoc = body || '<p>Sem conteudo.</p>';
            } else {
                bodyHtml.style.display = 'none';
                bodyText.style.display = 'block';
                bodyText.textContent = body || 'Sem conteudo.';
            }

            modal?.show();
        });

        confirmButton?.addEventListener('click', function () {
            modal?.hide();
            form?.requestSubmit();
        });
    });
</script>
@endpush
