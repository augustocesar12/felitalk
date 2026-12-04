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
            'enabledFeatureLabels' => $organization->enabledFeatureLabels(),
            'organizationSettings' => array_merge([
                'website' => '',
                'tutorials_enabled' => true,
                'share_current_conversation_history' => false,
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
            'tutorials_enabled' => ['nullable', 'boolean'],
            'share_current_conversation_history' => ['sometimes', 'required', 'boolean'],
        ]);

        $settings = array_merge($organization->settings ?? [], [
            'website' => $validated['website'] ?? '',
            'tutorials_enabled' => filter_var($request->input('tutorials_enabled', true), FILTER_VALIDATE_BOOL),
        ]);

        if (array_key_exists('share_current_conversation_history', $validated)) {
            $settings['share_current_conversation_history'] = $request->boolean('share_current_conversation_history');
        }

        unset($validated['share_current_conversation_history']);
        unset($validated['website']);
        unset($validated['tutorials_enabled']);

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
