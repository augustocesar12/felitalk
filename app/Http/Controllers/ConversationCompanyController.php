<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\CustomerCompany;
use App\Services\Customers\ConversationCompanyResolver;
use App\Services\Customers\CustomerCompanyAccess;
use App\Services\Customers\CustomerCompanyContactService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ConversationCompanyController extends Controller
{
    public function update(
        Request $request,
        Conversation $conversation,
        ConversationPermissionService $permissions,
        ConversationCompanyResolver $resolver,
        CustomerCompanyAccess $companyAccess,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user && $permissions->canEditContact($user, $conversation), 403);
        $validated = $request->validate([
            'customer_company_id' => ['nullable', Rule::exists('customer_companies', 'id')->where('organization_id', $user->organization_id)],
        ]);
        $company = filled($validated['customer_company_id'] ?? null)
            ? CustomerCompany::query()->where('organization_id', $user->organization_id)->findOrFail($validated['customer_company_id'])
            : null;
        abort_unless(! $company || $companyAccess->canView($user, $company), 403);
        $resolver->changeContext($conversation, $company, $user);

        return back()->with('success', $company ? 'Contexto empresarial atualizado.' : 'Contexto empresarial removido.');
    }

    public function link(
        Request $request,
        Conversation $conversation,
        ConversationPermissionService $permissions,
        ConversationCompanyResolver $resolver,
        CustomerCompanyAccess $companyAccess,
        CustomerCompanyContactService $contactLinks,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user && $conversation->contact && $permissions->canEditContact($user, $conversation), 403);
        $validated = $request->validate([
            'customer_company_id' => ['required', Rule::exists('customer_companies', 'id')->where('organization_id', $user->organization_id)],
            'role' => ['nullable', 'string', 'max:100'],
            'position' => ['nullable', 'string', 'max:150'],
            'is_primary' => ['nullable', 'boolean'],
        ]);
        $company = CustomerCompany::query()->where('organization_id', $user->organization_id)->findOrFail($validated['customer_company_id']);
        abort_unless($companyAccess->canLinkContacts($user, $company), 403);

        DB::transaction(function () use ($company, $contactLinks, $conversation, $resolver, $user, $validated): void {
            $contactLinks->link($company, $conversation->contact, $validated, $user);
            $resolver->changeContext($conversation, $company, $user);
        });

        return back()->with('success', 'Contato vinculado e empresa definida neste atendimento.');
    }
}
