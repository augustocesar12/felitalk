<?php

namespace App\Http\Controllers;

use App\Services\Onboarding\OnboardingManager;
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
            'metaAllowed' => $organization->licensing_status === 'licensed' && $manager->providerAllowed($organization, 'whatsapp_meta'),
            'evolutionAllowed' => $organization->licensing_status === 'licensed' && $manager->providerAllowed($organization, 'evolution'),
            'instances' => $organization->whatsappInstances()->latest()->get(),
            'departments' => $organization->departments()->orderBy('sort_order')->get(),
            'users' => $organization->users()->where('is_active', true)->orderBy('name')->get(),
        ]);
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
