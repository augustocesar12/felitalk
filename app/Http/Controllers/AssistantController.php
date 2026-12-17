<?php

namespace App\Http\Controllers;

use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AssistantController extends Controller
{
    private function organization(Request $request, AssistantAccess $access): int
    {
        $user = $request->user();
        abort_unless($user?->is_active && $user->isAdmin() && $user->organization && $access->entitled($user->organization), 403);

        return (int) $user->organization_id;
    }

    private function configuration(int $organization): ?object
    {
        return DB::table('assistant_configurations as c')->join('assistant_workspaces as w', 'w.id', '=', 'c.assistant_workspace_id')
            ->where('c.organization_id', $organization)->where('w.organization_id', $organization)
            ->select('c.*', 'w.name as workspace_name')->first();
    }

    public function index(Request $request, AssistantAccess $access, AssistantLedger $ledger)
    {
        $organization = $this->organization($request, $access);
        $config = $this->configuration($organization);
        $data = ['configuration' => $config, 'summary' => null, 'records' => null, 'messages' => collect(), 'revisions' => collect()];
        if ($config) {
            $workspace = (int) $config->assistant_workspace_id;
            $query = $ledger->scope($organization, $workspace);
            $filter = $request->validate(['state' => ['nullable', 'in:posted,pending,void'], 'kind' => ['nullable', 'in:order,payment_reported,payment_verified,expense,supplier_paid,reimbursement_paid,note']]);
            $data['records'] = $query->when($filter['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
                ->when($filter['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))->latest('id')->paginate(25)->withQueryString();
            $data['summary'] = $ledger->summary($organization, $workspace);
            $data['messages'] = AssistantMessage::query()->where('organization_id', $organization)->where('assistant_workspace_id', $workspace)
                ->whereIn('state', ['pending', 'blocked'])->latest('id')->limit(20)->get();
            $data['revisions'] = DB::table('assistant_record_revisions')->where('organization_id', $organization)->latest('id')->limit(30)->get();
        }

        return view('assistant.index', $data);
    }

    public function review(Request $request, int $record, AssistantAccess $access, AssistantLedger $ledger)
    {
        $organization = $this->organization($request, $access);
        $config = $this->configuration($organization);
        abort_unless($config, 404);
        $data = $request->validate([
            'action' => ['required', 'in:save,void,verify_payment,pay_supplier,reimburse'],
            'reason' => ['required', 'string', 'max:500'],
            'kind' => ['nullable', 'in:order,expense,payment_reported'],
            'subject' => ['nullable', 'string', 'max:150'],
            'amount_cents' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'reference_id' => ['nullable', 'integer', 'min:1'],
            'payer' => ['nullable', 'in:member,organization,unpaid'],
            'member' => ['nullable', 'string', 'max:150'],
            'supplier_paid' => ['nullable', 'boolean'],
            'items' => ['nullable', 'string', 'max:4000'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
        $candidate = $data;
        $candidate['amount_cents'] = isset($data['amount_cents']) ? (int) $data['amount_cents'] : null;
        $candidate['reference_id'] = isset($data['reference_id']) ? (int) $data['reference_id'] : null;
        $candidate['supplier_paid'] = $request->boolean('supplier_paid');
        $candidate['items'] = [];
        foreach (preg_split('/\r?\n/', $data['items'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $parts = explode('|', $line);
            if (count($parts) !== 3 || ! ctype_digit(trim($parts[1])) || ! ctype_digit(trim($parts[2]))) {
                throw ValidationException::withMessages(['items' => 'Use sabor|quantidade|preço em centavos, um por linha.']);
            }
            $candidate['items'][] = ['flavor' => trim($parts[0]), 'quantity' => (int) trim($parts[1]), 'unit_price_cents' => (int) trim($parts[2])];
        }
        $ok = $ledger->review($organization, (int) $config->assistant_workspace_id, $record, (int) $request->user()->id,
            $data['action'], $data['reason'], $candidate);
        if (! $ok) {
            throw ValidationException::withMessages(['record' => 'Dados insuficientes, registro já confirmado ou com dependências. Nenhuma alteração foi aplicada.']);
        }

        return redirect()->route('assistant.index')->with('success', 'Revisão registrada.');
    }

    public function export(Request $request, AssistantAccess $access, AssistantLedger $ledger): StreamedResponse
    {
        $organization = $this->organization($request, $access);
        $config = $this->configuration($organization);
        abort_unless($config, 404);
        return response()->streamDownload(function () use ($organization, $config, $ledger): void {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['ID', 'Tipo', 'Estado', 'Referência', 'Valor em centavos', 'Quantidade', 'Data'], ';', '"', '');
            foreach ($ledger->scope($organization, (int) $config->assistant_workspace_id)->orderBy('id')->cursor() as $record) {
                fputcsv($out, [(int) $record->id, $record->kind, $record->state, $record->related_record_id, $record->amount_cents,
                    $record->quantity, $record->created_at?->format('Y-m-d H:i:s')], ';', '"', '');
            }
            fclose($out);
        }, 'assistant-registros.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
