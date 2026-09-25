<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function __invoke(Request $request, string $id, string $hash)
    {
        // Accept links sent before the switch to host-independent signatures, too.
        if (! $request->hasValidSignature(false) && ! $request->hasValidSignature()) {
            return response()->view('auth.verification-result', ['verified' => false], 400);
        }

        $user = User::query()->whereKey($id)->where('is_active', true)->first();
        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->view('auth.verification-result', ['verified' => false], 400);
        }
        $domainOrganization = $request->attributes->get('domain_organization');
        if ($domainOrganization && $user->organization_id !== $domainOrganization->id) {
            return response()->view('auth.verification-result', ['verified' => false], 400);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));

            $organization = $user->organization;
            if ($organization && $user->isAdmin()) {
                $settings = $organization->settings ?? [];
                if (($settings['onboarding_status'] ?? null) === 'email_pending') {
                    $settings['onboarding_status'] = 'whatsapp_pending';
                }
                $settings['email_verified_at'] = now()->toIso8601String();
                $organization->forceFill(['settings' => $settings])->save();
            }
        }

        if ($request->user()?->is($user)) {
            return redirect()->route('onboarding.show')->with('success', 'E-mail confirmado. Continue a configuração inicial da sua empresa.');
        }

        return view('auth.verification-result', ['verified' => true]);
    }
}
