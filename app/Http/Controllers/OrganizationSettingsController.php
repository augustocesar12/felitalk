<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrganizationSettingsController extends Controller
{
    public function edit(Request $request): View|RedirectResponse
    {
        abort_unless($request->user()?->canManageCompanySettings(), 403);

        $organization = $this->resolveOrganization($request);

        if (! $organization) {
            return redirect('/')->with('error', 'Crie uma organizacao antes de configurar a empresa.');
        }

        return view('settings.organization.form', [
            'organization' => $organization,
            'organizationSettings' => array_merge([
                'website' => '',
            ], $organization->settings ?? []),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->canManageCompanySettings(), 403);

        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'document' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'timezone' => ['required', 'string', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
        ]);

        $settings = array_merge($organization->settings ?? [], [
            'website' => $validated['website'] ?? '',
        ]);

        unset($validated['website']);

        $organization->update($validated + [
            'settings' => $settings,
        ]);

        return redirect()
            ->route('settings.organization.edit')
            ->with('success', 'Dados da empresa atualizados com sucesso.');
    }

    private function resolveOrganization(Request $request): ?Organization
    {
        if ($request->user()?->organization_id) {
            return Organization::query()->find($request->user()->organization_id);
        }

        return Organization::query()->orderBy('id')->first();
    }
}
