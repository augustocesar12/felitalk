<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class MetaPopupSecurityHeadersTest extends TestCase
{
    #[DataProvider('pages')]
    public function test_popup_exception_is_limited_to_signup_pages(string $method, string $name, string $policy): void
    {
        $request = Request::create('/test', $method);
        $route = (new Route($method, '/test', fn () => null))->name($name);
        $request->setRouteResolver(fn () => $route);

        $response = (new SecurityHeaders)->handle($request, fn () => new Response('OK'));

        $this->assertSame($policy, $response->headers->get('Cross-Origin-Opener-Policy'));
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public static function pages(): array
    {
        return [
            'onboarding' => ['GET', 'onboarding.show', 'same-origin-allow-popups'],
            'channels' => ['GET', 'settings.whatsapp-instances.index', 'same-origin-allow-popups'],
            'conversations' => ['GET', 'conversations.index', 'same-origin'],
            'configuration API' => ['GET', 'settings.whatsapp.meta.configuration', 'same-origin'],
            'connect API' => ['POST', 'settings.whatsapp.meta.connect', 'same-origin'],
            'onboarding actions' => ['POST', 'onboarding.start', 'same-origin'],
            'non-GET' => ['POST', 'onboarding.show', 'same-origin'],
        ];
    }
}
