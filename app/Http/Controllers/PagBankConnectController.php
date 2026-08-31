<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Services\Payments\PagBankConnectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
