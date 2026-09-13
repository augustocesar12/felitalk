<div class="modal fade" id="transferModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="border-radius:12px;border:1px solid #e9ecf0;">
            <div class="modal-header">
                <h5 class="modal-title" style="font-size:16px;font-weight:700;">Transferir atendimento</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                @if(! $canTransfer)
                    <div class="alert-erpro alert-warning-erpro" style="margin-bottom:0;">
                        <i class="bi bi-lock-fill"></i>
                        Voce nao tem permissao para transferir este atendimento.
                    </div>
                @else
                    <ul class="nav nav-tabs" role="tablist" style="margin-bottom:18px;">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#departmentTransferTab" type="button" role="tab">
                                <i class="bi bi-diagram-3"></i> Departamento
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#userTransferTab" type="button" role="tab">
                                <i class="bi bi-person-arrows"></i> Atendente
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="departmentTransferTab" role="tabpanel">
                            <form method="POST"
                                  action="{{ \App\Support\ConversationRoutes::url('conversations.transfer-department', $conversation) }}"
                                  data-swal-confirm="true"
                                  data-swal-icon="question"
                                  data-swal-title="Encaminhar para outro departamento?"
                                  data-swal-text="O atendimento saira da fila atual e sera enviado para o departamento selecionado."
                                  data-swal-confirm-button="Sim, encaminhar">
                                @csrf
                                <div class="row g-3">
                                    <div class="col-12">
                                        <div class="transfer-helper-card">
                                            <div class="transfer-helper-title">Estrutura disponivel</div>
                                            <div class="transfer-helper-subtitle">Departamentos internos tambem podem receber transferencia, mesmo quando nao aparecem no menu inicial do cliente.</div>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label-erpro">Departamento destino</label>
                                        <select name="department_id" class="form-control-erpro" required>
                                            <option value="">Selecione...</option>
                                            @foreach($departmentTransferOptions as $departmentOption)
                                                <option value="{{ $departmentOption['id'] }}" @disabled($departmentOption['is_current'])>
                                                    {{ $departmentOption['label'] }}@if($departmentOption['is_current']) (atual) @endif
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-12" style="font-size:12.5px;color:#6b7280;">
                                        Ao encaminhar, o atendimento volta para a fila do departamento destino e fica sem atendente atribuido.
                                    </div>
                                    <div class="col-12">
                                        <div class="alert-erpro alert-info-erpro" style="margin:0;">
                                            <i class="bi bi-bell"></i>
                                            O aviso por WhatsApp sera enviado para os usuarios responsaveis ou gestores do departamento destino que estiverem ativos, com telefone cadastrado e dentro do horario configurado.
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label-erpro">Motivo ou observacao</label>
                                        <textarea name="reason" rows="3" class="form-control-erpro" placeholder="Ex.: Encaminhado para analise da coordenacao."></textarea>
                                    </div>
                                </div>
                                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:18px;">
                                    <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Cancelar</button>
                                    <button type="submit" class="btn-primary-erpro">
                                        <i class="bi bi-send"></i> Encaminhar
                                    </button>
                                </div>
                            </form>
                        </div>

                        <div class="tab-pane fade" id="userTransferTab" role="tabpanel">
                            <form method="POST"
                                  action="{{ \App\Support\ConversationRoutes::url('conversations.transfer-user', $conversation) }}"
                                  data-swal-confirm="true"
                                  data-swal-icon="question"
                                  data-swal-title="Transferir para outro atendente?"
                                  data-swal-text="O atendimento sera atribuido ao atendente selecionado dentro do departamento atual."
                                  data-swal-confirm-button="Sim, transferir">
                                @csrf
                                <div class="row g-3">
                                    <div class="col-12">
                                        <div class="transfer-helper-card">
                                            <div class="transfer-helper-title">Fila atual</div>
                                            <div class="transfer-helper-subtitle">Somente atendentes ativos do departamento atual aparecem aqui.</div>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label-erpro">Atendente do departamento atual</label>
                                        <select name="assigned_user_id" class="form-control-erpro" required>
                                            <option value="">Selecione...</option>
                                            @foreach($currentDepartmentUsers as $userOption)
                                                <option value="{{ $userOption['id'] }}" @selected($userOption['is_current'])>
                                                    {{ $userOption['label'] }}@if($userOption['meta'] !== '') - {{ $userOption['meta'] }}@endif
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-12">
                                        <div class="alert-erpro alert-info-erpro" style="margin:0;">
                                            <i class="bi bi-bell"></i>
                                            O aviso por WhatsApp sera enviado somente para o atendente selecionado, respeitando telefone cadastrado e horario configurado.
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label-erpro">Motivo ou observacao</label>
                                        <textarea name="reason" rows="3" class="form-control-erpro" placeholder="Ex.: Transferido para atendimento especializado."></textarea>
                                    </div>
                                </div>
                                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:18px;">
                                    <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Cancelar</button>
                                    <button type="submit" class="btn-primary-erpro">
                                        <i class="bi bi-person-check"></i> Transferir
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
