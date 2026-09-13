<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Services\Payments\PagBankConnectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PagBankConnectController extends Controller
{
    public function __construct(private readonly PagBankConnectService $connectService) {}

    public function redirect(Request $request, Department $department): RedirectResponse
    {
        $this->authorizeDepartment($request, $department);

        if ($department->payment_provider !== 'pagbank') {
            return back()->with('error', 'Selecione e salve o PagBank como provider antes de conectar a conta.');
        }

        try {
            $state = Str::random(64);
            $states = (array) $request->session()->get('pagbank_connect_states', []);
            $states[$state] = [
                'department_id' => $department->id,
                'environment' => $department->paymentEnvironment(),
                'created_at' => now()->timestamp,
            ];
            $request->session()->put('pagbank_connect_states', $states);

            return redirect()->away($this->connectService->authorizationUrl($department, $state));
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = (string) $request->query('state', '');
        $states = (array) $request->session()->get('pagbank_connect_states', []);
        $authorization = $states[$state] ?? null;
        unset($states[$state]);
        $request->session()->put('pagbank_connect_states', $states);

        abort_unless(is_array($authorization) && now()->timestamp - (int) ($authorization['created_at'] ?? 0) <= 600, 419);

        $department = Department::query()->findOrFail((int) $authorization['department_id']);
        $this->authorizeDepartment($request, $department);

        if ($request->filled('error')) {
            return redirect()->route('settings.departments.edit', $department)
                ->with('error', 'A autorização da conta PagBank foi recusada ou cancelada.');
        }

        if ($department->paymentEnvironment() !== ($authorization['environment'] ?? null)) {
            return redirect()->route('settings.departments.edit', $department)
                ->with('error', 'O ambiente PagBank foi alterado durante a autorização. Inicie a conexão novamente.');
        }

        $code = trim((string) $request->query('code', ''));

        if ($code === '') {
            return redirect()->route('settings.departments.edit', $department)
                ->with('error', 'O PagBank não retornou o código de autorização.');
        }

        try {
            $this->connectService->exchangeAuthorizationCode($department, $code);

            return redirect()->route('settings.departments.edit', $department)
                ->with('success', 'Conta PagBank conectada com sucesso. Agora teste a comunicação.');
        } catch (Throwable $exception) {
            return redirect()->route('settings.departments.edit', $department)
                ->with('error', $exception->getMessage());
        }
    }

    public function disconnect(Request $request, Department $department): RedirectResponse
    {
        $this->authorizeDepartment($request, $department);
        $this->connectService->disconnect($department);

        return back()->with('success', 'Conta PagBank desconectada deste departamento.');
    }

    public function storeApplication(Request $request, Department $department): RedirectResponse
    {
        $this->authorizeDepartment($request, $department);

        if ($department->payment_provider !== 'pagbank') {
            return back()->with('error', 'Selecione e salve o PagBank antes de registrar a aplicação Connect.');
        }

        $application = $this->connectService->applicationSummary($department);
        if (($application['source'] ?? null) === 'database' && filled($application['client_id'] ?? null)) {
            return back()->with('success', 'A aplicação Connect deste ambiente já está registrada. O Client ID existente foi mantido.');
        }

        $validated = $request->validate([
            'pagbank_application_name' => ['nullable', 'string', 'max:80'],
            'pagbank_application_description' => ['nullable', 'string', 'max:255'],
            'pagbank_application_site' => ['nullable', 'url:https', 'max:255'],
            'pagbank_application_logo' => ['nullable', 'url:https', 'max:255'],
            'pagbank_platform_token' => ['nullable', 'string', 'max:4000'],
        ]);

        $platformToken = trim((string) ($validated['pagbank_platform_token'] ?? ''));
        if ($platformToken === '') {
            $platformToken = trim((string) (($department->payment_credentials ?? [])['api_key'] ?? ($department->payment_settings ?? [])['api_key'] ?? ''));
        }

        if ($platformToken === '') {
            throw ValidationException::withMessages([
                'pagbank_platform_token' => 'Informe o token PagBank ou salve primeiro o token nas configurações do provedor.',
            ]);
        }

        try {
            $this->connectService->createApplicationFromToken($department, $platformToken, [
                'name' => $validated['pagbank_application_name'] ?? null,
                'description' => $validated['pagbank_application_description'] ?? '',
                'site' => $validated['pagbank_application_site'] ?? null,
                'logo' => $validated['pagbank_application_logo'] ?? null,
            ]);

            return back()->with('success', 'Client ID e Client Secret obtidos no PagBank e armazenados com segurança. Agora conecte a conta vendedora.');
        } catch (Throwable $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }
    }

    public function downloadHomologationArtifact(Request $request, Department $department, string $artifact): StreamedResponse
    {
        $this->authorizeDepartment($request, $department);
        $allowed = [
            'application-request',
            'application-response',
            'authorization-redirect',
            'token-request',
            'token-response',
            'refresh-request',
            'refresh-response',
        ];
        abort_unless(in_array($artifact, $allowed, true), 404);

        $path = $this->connectService->homologationArtifactPath($department, $artifact);
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download(
            $path,
            'pagbank-connect-'.$department->id.'-'.$artifact.'.json',
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    private function authorizeDepartment(Request $request, Department $department): void
    {
        $user = $request->user();
        abort_unless(
            $user
            && $user->hasGlobalManagementAccess()
            && $department->organization_id === $user->organization_id,
            403
        );
    }
}
