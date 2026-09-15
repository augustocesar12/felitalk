<div class="modal fade" id="contactEditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content" style="border-radius:12px;border:1px solid #e9ecf0;">
            <div class="modal-header">
                <h5 class="modal-title" style="font-size:16px;font-weight:700;">Editar contato</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form method="POST" action="{{ route('conversations.contact.update', $conversation) }}">
                @csrf
                @method('PUT')
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label-erpro">Nome</label>
                            <input type="text" id="conversationContactName" name="name" class="form-control-erpro" value="{{ old('name', $conversation->contact?->name) }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Telefone</label>
                            <input type="text" id="conversationContactPhone" name="phone" class="form-control-erpro" value="{{ old('phone', $conversation->contact?->phone) }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">Tipo</label>
                            <select id="conversationContactType" name="contact_type" class="form-control-erpro" required>
                                @foreach($contactTypeOptions as $value => $label)
                                    <option value="{{ $value }}" @selected(old('contact_type', $conversation->contact?->contact_type ?? 'unknown') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">E-mail</label>
                            <input type="email" id="conversationContactEmail" name="email" class="form-control-erpro" value="{{ old('email', $conversation->contact?->email) }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">Documento</label>
                            <input type="text" id="conversationContactDocument" name="document" class="form-control-erpro" value="{{ old('document', $conversation->contact?->document) }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">URL da foto</label>
                            <input type="url" id="conversationContactPhotoUrl" name="photo_url" class="form-control-erpro" value="{{ old('photo_url', $conversation->contact?->photoUrl()) }}" placeholder="https://...">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Relacionamento</label>
                            <input type="text" id="conversationContactRelationship" name="relationship" class="form-control-erpro" value="{{ old('relationship', $conversation->contact?->relationship) }}" placeholder="Ex.: Cliente, representante, responsável financeiro">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Tags existentes</label>
                            <select name="tag_ids[]" class="form-control-erpro" multiple size="5">
                                @foreach($contactTags as $tag)
                                    <option value="{{ $tag->id }}" @selected(collect(old('tag_ids', $conversation->contact?->tags->pluck('id')->all() ?? []))->contains($tag->id))>{{ $tag->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-12">
                            <hr style="margin:4px 0;">
                        </div>

                        @if(app(\App\Services\Features\FeatureManager::class)->enabled($conversation->organization, 'school'))
                        <div class="col-md-6">
                            <label class="form-label-erpro">Alunos vinculados</label>
                            <select id="conversationContactStudentIds" name="student_ids[]" class="form-control-erpro" multiple size="6">
                                @foreach($contactStudents as $student)
                                    <option
                                        value="{{ $student->id }}"
                                        data-prefill-name="{{ $student->name }}"
                                        data-prefill-phone="{{ $student->phone }}"
                                        data-prefill-email="{{ $student->email }}"
                                        data-prefill-document="{{ $student->document }}"
                                        data-prefill-type="{{ $student->contact_type ?: 'student' }}"
                                        data-prefill-relationship="{{ $student->relationship ?: 'student' }}"
                                        data-prefill-notes="{{ $student->notes }}"
                                        @selected(collect(old('student_ids', $conversation->contact?->students->pluck('id')->all() ?? []))->contains($student->id))
                                    >{{ $student->name }}</option>
                                @endforeach
                            </select>
                            <div style="font-size:12px;color:#6b7280;margin-top:4px;">Segure Ctrl para selecionar mais de um aluno.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-erpro">Turmas vinculadas</label>
                            <select name="classroom_ids[]" class="form-control-erpro" multiple size="6">
                                @foreach($contactClassrooms as $classroom)
                                    <option value="{{ $classroom->id }}" @selected(collect(old('classroom_ids', $conversation->contact?->classrooms->pluck('id')->all() ?? []))->contains($classroom->id))>{{ $classroom->name }}</option>
                                @endforeach
                            </select>
                            <div style="font-size:12px;color:#6b7280;margin-top:4px;">Use para marcar em quais turmas esse contato atua ou representa alunos.</div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label-erpro">Criar novos alunos</label>
                            <textarea name="new_students" rows="4" class="form-control-erpro" placeholder="Um por linha ou separados por virgula">{{ old('new_students') }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-erpro">Criar novas turmas</label>
                            <textarea name="new_classrooms" rows="4" class="form-control-erpro" placeholder="Um por linha ou separados por virgula">{{ old('new_classrooms') }}</textarea>
                        </div>
                        @endif
                        <div class="col-md-4">
                            <label class="form-label-erpro">Criar novas tags</label>
                            <textarea name="new_tags" rows="4" class="form-control-erpro" placeholder="Ex.: financeiro, rematricula, prioritario">{{ old('new_tags') }}</textarea>
                        </div>

                        <div class="col-12">
                            <label class="form-label-erpro">Observacoes</label>
                            <textarea id="conversationContactNotes" name="notes" rows="4" class="form-control-erpro">{{ old('notes', $conversation->contact?->notes) }}</textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer" style="border-top:1px solid #e9ecf0;">
                    <button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn-primary-erpro">
                        <i class="bi bi-check2"></i> Salvar contato
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
