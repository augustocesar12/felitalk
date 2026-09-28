<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\CustomerCompany;
use App\Services\Customers\ConversationCompanyResolver;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConversationCompanyController extends Controller
{
    public function update(
        Request $request,
        Conversation $conversation,
        ConversationPermissionService $permissions,
        ConversationCompanyResolver $resolver,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user && $permissions->canEditContact($user, $conversation), 403);
        $validated = $request->validate([
            'customer_company_id' => ['nullable', Rule::exists('customer_companies', 'id')->where('organization_id', $user->organization_id)],
        ]);
        $company = filled($validated['customer_company_id'] ?? null)
            ? CustomerCompany::query()->where('organization_id', $user->organization_id)->findOrFail($validated['customer_company_id'])
            : null;
        $resolver->changeContext($conversation, $company, $user);

        return back()->with('success', $company ? 'Contexto empresarial atualizado.' : 'Contexto empresarial removido.');
    }
}
