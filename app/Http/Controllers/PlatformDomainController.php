<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\OrganizationDomain;
use App\Models\PlatformAuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PlatformDomainController extends Controller
{
    public function index(): View
    {
        return view('platform.domains', [
            'domains' => OrganizationDomain::query()->with('organization')->orderBy('domain')->get(),
            'organizations' => Organization::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['organization_id' => ['required', 'exists:organizations,id'], 'domain' => ['required', 'string', 'max:253'], 'is_primary' => ['nullable', 'boolean']]);
        $domain = strtolower(rtrim(preg_replace('#^https?://#i', '', trim($data['domain'])), './'));
        if (str_contains($domain, '/') || ! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw ValidationException::withMessages(['domain' => 'Informe apenas um domínio válido, sem protocolo ou caminho.']);
        }
        if (in_array($domain, ['localhost', parse_url((string) config('app.url'), PHP_URL_HOST)], true)) {
            throw ValidationException::withMessages(['domain' => 'O domínio principal da plataforma não pode ser vinculado a uma única empresa.']);
        }

        if ($request->boolean('is_primary')) {
            OrganizationDomain::query()->where('organization_id', $data['organization_id'])->update(['is_primary' => false]);
        }
        $organizationDomain = OrganizationDomain::query()->create([
            'organization_id' => $data['organization_id'],
            'domain' => $domain,
            'verification_token' => Str::random(48),
            'type' => 'custom',
            'status' => 'pending_verification',
            'ssl_status' => 'pending',
            'is_primary' => $request->boolean('is_primary'),
        ]);
        $this->audit($request, 'domain.created', $organizationDomain);

        return back()->with('success', 'Domínio cadastrado. Publique o registro TXT indicado e clique em verificar.');
    }

    public function verify(Request $request, OrganizationDomain $domain): RedirectResponse
    {
        $domain->update(['last_checked_at' => now()]);
        $records = @dns_get_record('_felitalk-verification.'.$domain->domain, DNS_TXT) ?: [];
        $verified = collect($records)->contains(fn (array $record) => hash_equals($domain->verification_token, (string) ($record['txt'] ?? '')));
        if (! $verified) {
            return back()->withErrors(['domain' => 'Registro TXT ainda não encontrado. Aguarde a propagação do DNS e tente novamente.']);
        }

        $domain->update(['status' => 'pending_ssl', 'verified_at' => now()]);
        $this->audit($request, 'domain.verified', $domain);

        return back()->with('success', 'Domínio verificado. Ative o certificado TLS e marque o domínio como ativo antes de usá-lo.');
    }

    public function destroy(Request $request, OrganizationDomain $domain): RedirectResponse
    {
        $this->audit($request, 'domain.deleted', $domain);
        $domain->delete();

        return back()->with('success', 'Domínio removido. O DNS e o certificado também devem ser retirados da infraestrutura.');
    }

    public function activate(Request $request, OrganizationDomain $domain): RedirectResponse
    {
        if (! $domain->verified_at || $domain->status !== 'pending_ssl') {
            return back()->withErrors(['domain' => 'Valide o DNS antes de ativar o domínio.']);
        }
        $domain->update(['status' => 'active', 'ssl_status' => 'active']);
        $this->audit($request, 'domain.activated', $domain);
        return back()->with('success', 'Domínio e TLS marcados como ativos.');
    }

    private function audit(Request $request, string $action, OrganizationDomain $domain): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'organization_id' => $domain->organization_id,
            'action' => $action,
            'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(),
            'metadata' => ['domain' => $domain->domain],
        ]);
    }
}
