<?php

namespace App\Http\Controllers;

use App\Models\MetaEmbeddedSignupSetting;
use App\Models\PlatformAuditLog;
use App\Services\WhatsApp\MetaEmbeddedSignupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class PlatformMetaController extends Controller
{
    public function edit(): View
    {
        $setting = MetaEmbeddedSignupSetting::query()->latest('id')->first();

        return view('platform.meta', compact('setting'));
    }

    public function update(Request $request): RedirectResponse
    {
        $setting = MetaEmbeddedSignupSetting::query()->latest('id')->first();
        $data = $request->validate([
            'app_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:40'],
            'app_secret' => [$setting ? 'nullable' : 'required', 'string', 'min:20', 'max:500'],
            'configuration_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:80'],
            'business_id' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:40'],
            'system_user_token' => ['nullable', 'string', 'min:20', 'max:4000'],
            'graph_version' => ['required', 'string', 'regex:/^v[0-9]{2}\.0$/', 'max:30'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        foreach (['app_secret', 'system_user_token'] as $secret) {
            if (blank($data[$secret] ?? null)) {
                unset($data[$secret]);
            }
        }

        $data['is_active'] = $request->boolean('is_active');
        if (! $setting) {
            $data['verify_token'] = Str::random(64);
            $setting = MetaEmbeddedSignupSetting::query()->create($data);
        } else {
            $setting->update($data);
        }

        PlatformAuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'action' => 'meta.embedded_signup.updated',
            'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(),
            'metadata' => ['active' => $setting->is_active, 'app_id' => $setting->app_id, 'graph_version' => $setting->graph_version],
        ]);

        return back()->with('success', 'Configuração da Meta salva. Os segredos permanecem criptografados.');
    }

    public function test(Request $request, MetaEmbeddedSignupService $meta): RedirectResponse
    {
        $setting = MetaEmbeddedSignupSetting::query()->latest('id')->first();
        if (! $setting) {
            return back()->withErrors(['meta' => 'Salve a configuração antes de testar.']);
        }

        try {
            $app = $meta->test($setting);
            $setting->update([
                'last_tested_at' => now(),
                'last_test_status' => 'success',
                'last_test_message' => 'Aplicativo '.($app['name'] ?? $app['id'] ?? $setting->app_id).' identificado.',
            ]);

            PlatformAuditLog::query()->create([
                'actor_id' => $request->user()->id,
                'action' => 'meta.embedded_signup.tested',
                'route' => $request->route()?->getName(),
                'ip_address' => $request->ip(),
                'metadata' => ['success' => true],
            ]);

            return back()->with('success', 'Credenciais da Meta validadas com sucesso.');
        } catch (RuntimeException $exception) {
            $setting->update([
                'last_tested_at' => now(),
                'last_test_status' => 'failed',
                'last_test_message' => $exception->getMessage(),
            ]);

            return back()->withErrors(['meta' => $exception->getMessage()]);
        }
    }

    public function registerPhone(Request $request, MetaEmbeddedSignupService $meta): RedirectResponse
    {
        $setting = MetaEmbeddedSignupSetting::query()->latest('id')->first();
        if (! $setting) {
            return back()->withErrors(['platform_phone' => 'Salve a configuração da Meta antes de cadastrar o número.']);
        }

        try {
            $data = $request->validate([
                'waba_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:40'],
                'phone_number_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:40'],
                'verification_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
                'two_step_pin' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
            ]);
        } catch (ValidationException $exception) {
            return back()
                ->withErrors($exception->errors())
                ->withInput($request->except(['verification_code', 'two_step_pin']));
        }

        try {
            $phone = $meta->registerPlatformPhone(
                $setting,
                $data['waba_id'],
                $data['phone_number_id'],
                $data['two_step_pin'],
                $data['verification_code'] ?? null,
            );

            PlatformAuditLog::query()->create([
                'actor_id' => $request->user()->id,
                'action' => 'meta.platform_phone.registered',
                'route' => $request->route()?->getName(),
                'ip_address' => $request->ip(),
                'metadata' => [
                    'waba_id_suffix' => substr($data['waba_id'], -4),
                    'phone_number_id_suffix' => substr($data['phone_number_id'], -4),
                ],
            ]);

            return back()->with('success', 'Número '.($phone['display_phone_number'] ?? '').' registrado na Meta e webhook assinado com sucesso.');
        } catch (Throwable $exception) {
            $setting->forceFill([
                'platform_phone_last_status' => 'failed',
                'platform_phone_last_message' => $exception->getMessage(),
            ])->save();

            return back()
                ->withErrors(['platform_phone' => $exception->getMessage()])
                ->withInput($request->except(['verification_code', 'two_step_pin']));
        }
    }

    public function requestPhoneCode(Request $request, MetaEmbeddedSignupService $meta): RedirectResponse
    {
        $setting = MetaEmbeddedSignupSetting::query()->latest('id')->first();
        if (! $setting) {
            return back()->withErrors(['platform_phone' => 'Salve a configuração da Meta antes de solicitar o código.']);
        }

        $data = $request->validate([
            'waba_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:40'],
            'phone_number_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:40'],
            'code_method' => ['required', 'in:SMS,VOICE'],
        ]);

        try {
            $meta->requestPlatformPhoneVerification($setting, $data['waba_id'], $data['phone_number_id'], $data['code_method']);

            PlatformAuditLog::query()->create([
                'actor_id' => $request->user()->id,
                'action' => 'meta.platform_phone.verification_requested',
                'route' => $request->route()?->getName(),
                'ip_address' => $request->ip(),
                'metadata' => [
                    'method' => $data['code_method'],
                    'phone_number_id_suffix' => substr($data['phone_number_id'], -4),
                ],
            ]);

            return back()->with('success', 'Código de verificação solicitado à Meta. Informe o código recebido no cadastro final.');
        } catch (Throwable $exception) {
            $setting->forceFill([
                'platform_phone_last_status' => 'failed',
                'platform_phone_last_message' => $exception->getMessage(),
            ])->save();

            return back()->withErrors(['platform_phone' => $exception->getMessage()])->withInput();
        }
    }
}
