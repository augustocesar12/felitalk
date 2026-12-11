<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\User;
use App\Services\Onboarding\OnboardingManager;
use App\Services\Onboarding\OnboardingSetupService;
use App\Services\Onboarding\ProductReadiness;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class OnboardingController extends Controller
{
    public function show(Request $request, OnboardingManager $manager): View
    {
        $user = $request->user();
        abort_unless($user?->canManageCompanySettings(), 403);
        $organization = $user->organization;
        $state = $manager->state($organization);

        return view('onboarding.show', [
            'organization' => $organization,
            'state' => $state,
            'diagnostics' => $manager->diagnostics($organization),
            'readiness' => app(ProductReadiness::class)->forUser($user, $state),
            'metaAllowed' => $organization->licensing_status === 'licensed' && $manager->providerAllowed($organization, 'whatsapp_meta'),
            'evolutionAllowed' => $organization->licensing_status === 'licensed' && $manager->providerAllowed($organization, 'evolution'),
            'instances' => $organization->whatsappInstances()->where('is_active', true)->latest()->get(),
            'departments' => $organization->departments()->orderBy('sort_order')->get(),
            'users' => $organization->users()->where('is_active', true)->orderBy('name')->get(),
            'roles' => User::roleOptions(),
            'defaultDepartment' => $organization->departments()->where('is_default', true)->first()
                ?: $organization->departments()->orderBy('sort_order')->first(),
        ]);
    }

    public function updateOrganization(Request $request, OnboardingSetupService $setup): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'legal_name' => ['nullable', 'string', 'max:200'],
            'document' => ['required', 'string', 'max:30'], 'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30'], 'timezone' => ['required', 'timezone'],
        ]);
        try {
            $setup->updateOrganization($request->user()->organization, $request->user(), $data);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Dados da organização salvos.');
    }

    public function storeDepartment(Request $request, OnboardingSetupService $setup): RedirectResponse
    {
        return $this->persistDepartment($request, $setup);
    }

    public function updateDepartment(Request $request, Department $department, OnboardingSetupService $setup): RedirectResponse
    {
        return $this->persistDepartment($request, $setup, $department);
    }

    public function destroyDepartment(Request $request, Department $department, OnboardingSetupService $setup): RedirectResponse
    {
        try {
            $setup->deleteDepartment($request->user()->organization, $request->user(), $department);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Departamento removido.');
    }

    public function inviteMember(Request $request, OnboardingSetupService $setup): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email', 'max:190'],
            'role' => ['required', 'in:admin,manager,responsible,attendant,viewer'],
            'department_ids' => ['nullable', 'array'], 'department_ids.*' => ['integer'],
        ]);
        try {
            $setup->inviteMember($request->user()->organization, $request->user(), $data);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', $e instanceof RuntimeException ? $e->getMessage() : 'Usuário salvo, mas não foi possível enviar o convite.');
        }

        return back()->with('success', 'Membro convidado e vinculado à equipe.');
    }

    public function saveOperations(Request $request, OnboardingSetupService $setup): RedirectResponse
    {
        $data = $request->validate([
            'department_id' => ['required', 'integer'], 'initial_message' => ['nullable', 'string', 'max:2000'],
            'is_public_entry' => ['nullable', 'boolean'], 'show_attendant_name_on_messages' => ['nullable', 'boolean'],
        ]);
        try {
            $setup->saveOperations($request->user()->organization, $request->user(), $data);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Configuração operacional salva.');
    }

    private function persistDepartment(Request $request, OnboardingSetupService $setup, ?Department $department = null): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'slug' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'], 'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'], 'is_public_entry' => ['nullable', 'boolean'],
        ]);
        try {
            $setup->saveDepartment($request->user()->organization, $request->user(), $data, $department);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Departamento salvo.');
    }

    public function start(Request $request, OnboardingManager $manager): RedirectResponse
    {
        try {
            $manager->start($request->user()->organization, $request->user());

            return back()->with('success', 'Onboarding iniciado. Seu progresso ficará salvo.');
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }

    public function completeStep(Request $request, string $step, OnboardingManager $manager): RedirectResponse
    {
        try {
            $manager->completeStep($request->user()->organization, $request->user(), $step);

            return back()->with('success', 'Etapa concluída.');
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }

    public function complete(Request $request, OnboardingManager $manager): RedirectResponse
    {
        try {
            $manager->complete($request->user()->organization, $request->user());

            return redirect()->route('conversations.index')->with('success', 'Configuração concluída. O FeliTalk está pronto para uso.');
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }

    public function revisit(Request $request, string $step, OnboardingManager $manager): RedirectResponse
    {
        try {
            $manager->revisit($request->user()->organization, $request->user(), $step);

            return back();
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }
}
