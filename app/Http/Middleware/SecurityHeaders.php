<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', $request->routeIs('attachments.temporary.*') ? 'no-referrer' : 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        // Meta's OAuth popup must retain its opener to deliver the code and signup events.
        $allowsMetaPopup = $request->isMethod('GET') && $request->routeIs(
            'onboarding.show',
            'settings.whatsapp-instances.index',
        );
        $response->headers->set('Cross-Origin-Opener-Policy', $allowsMetaPopup ? 'same-origin-allow-popups' : 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', $request->is('embed/*') ? 'cross-origin' : 'same-origin');

        if ($request->isSecure() && app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
