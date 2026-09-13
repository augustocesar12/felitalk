<?php

use App\Http\Middleware\AuthenticateEmbeddedSession;
use App\Http\Middleware\AuthenticateIntegration;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureOrganizationTenant;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\ResolveOrganizationDomain;
use App\Http\Middleware\ResolvePlatformView;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            ResolveOrganizationDomain::class,
            ResolvePlatformView::class,
            SecurityHeaders::class,
        ]);
        $middleware->alias([
            'platform.admin' => EnsurePlatformAdmin::class,
            'feature' => EnsureFeatureEnabled::class,
            'tenant' => EnsureOrganizationTenant::class,
            'integration' => AuthenticateIntegration::class,
            'embedded' => AuthenticateEmbeddedSession::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'webhooks/evolution-go',
            'webhooks/evolution-go/*',
            'webhooks/abacatepay',
            'webhooks/abacatepay/*',
            'webhooks/pagbank',
            'webhooks/asaas',
            'webhooks/platform-billing/pagbank',
            'webhooks/platform-billing/asaas',
            'webhooks/whatsapp-cloud-api',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
