@if($canChangeCompanyContext && $conversationCompanyCandidates->isNotEmpty())
    <details class="ft-more-actions" style="margin-top:8px;">
        <summary>Vincular a outra empresa</summary>
        <form method="POST" action="{{ route('conversations.customer-company.link', $conversation) }}">
            @csrf
            <label class="form-label-erpro" style="margin-top:8px;">Empresa existente</label>
            <select name="customer_company_id" class="form-control-erpro" data-placeholder="Buscar por nome ou documento" required>
                <option value="">Selecione</option>
                @foreach($conversationCompanyCandidates as $company)
                    <option value="{{ $company->id }}">{{ $company->displayName() }}{{ $company->tax_id ? ' · '.$company->tax_id : '' }}</option>
                @endforeach
            </select>
            <input name="role" class="form-control-erpro" maxlength="100" placeholder="Papel, ex.: Sócio" style="margin-top:8px;">
            <input name="position" class="form-control-erpro" maxlength="150" placeholder="Cargo, ex.: Financeiro" style="margin-top:8px;">
            <label style="display:block;margin-top:8px;"><input type="checkbox" name="is_primary" value="1"> Contato principal</label>
            <button type="submit" class="btn-primary-erpro" style="margin-top:8px;">Vincular e usar nesta conversa</button>
        </form>
    </details>
@endif
@if($canCreateCompanyFromConversation)
    <a href="{{ route('customer-companies.create', ['link_conversation_id' => $conversation->id]) }}" class="btn-outline-erpro" style="display:inline-flex;margin-top:8px;">Cadastrar nova empresa</a>
@endif
