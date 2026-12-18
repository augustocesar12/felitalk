<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeAssistantHistory;
use App\Jobs\ImportAssistantHistory;
use App\Models\AssistantMessage;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantLedger;
use App\Services\Assistant\AssistantPizzaOrders;
use App\Services\Storage\AttachmentStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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
            $data['catalog'] = DB::table('assistant_catalog_items')->where('organization_id', $organization)
                ->where('assistant_workspace_id', $workspace)->orderBy('name')->get();
            $data['messages'] = AssistantMessage::query()->where('organization_id', $organization)->where('assistant_workspace_id', $workspace)
                ->whereIn('state', ['pending', 'blocked'])->latest('id')->limit(20)->get();
            $data['revisions'] = DB::table('assistant_record_revisions as r')->join('assistant_records as a', 'a.id', '=', 'r.assistant_record_id')
                ->where('r.organization_id', $organization)->where('a.organization_id', $organization)
                ->where('a.assistant_workspace_id', $workspace)->select('r.*')->latest('r.id')->limit(30)->get();
        }

        return view('assistant.index', $data);
    }

    public function history(Request $request, AssistantAccess $access)
    {
        $organization = $this->organization($request, $access);
        $configuration = $this->configuration($organization);
        abort_unless($configuration, 404);
        $groups = DB::table('assistant_groups')->where('organization_id', $organization)
            ->where('assistant_channel_id', $configuration->assistant_channel_id)->where('is_active', true)->get();
        $imports = DB::table('assistant_history_imports')->where('organization_id', $organization)
            ->where('assistant_workspace_id', $configuration->assistant_workspace_id)->latest('id')->limit(10)->get();
        $messages = AssistantMessage::query()->where('organization_id', $organization)
            ->where('assistant_workspace_id', $configuration->assistant_workspace_id)->whereNotNull('assistant_history_import_id')
            ->orderByDesc('historical_at')->orderByDesc('id')->paginate(25);
        $attachments = DB::table('assistant_attachments')->where('organization_id', $organization)
            ->whereIn('assistant_message_id', $messages->pluck('id'))->get()->keyBy('assistant_message_id');

        return view('assistant.history', compact('configuration', 'groups', 'imports', 'messages', 'attachments'));
    }

    public function importHistory(Request $request, AssistantAccess $access)
    {
        $organization = $this->organization($request, $access);
        $configuration = $this->configuration($organization);
        abort_unless($configuration, 404);
        $data = $request->validate(['group' => ['required', 'string', 'max:100'], 'archive' => ['required', 'file', 'max:51200'],
            'confirm_group' => ['accepted']]);
        abort_unless($access->group($organization, (int) $configuration->assistant_channel_id, $data['group']), 403);
        $file = $data['archive'];
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['txt', 'zip'], true) || ($ext === 'txt' && $file->getSize() > 5 * 1024 * 1024)
            || ($ext === 'zip' && ! class_exists(\ZipArchive::class))) {
            throw ValidationException::withMessages(['archive' => 'Envie TXT de até 5 MB ou ZIP de até 50 MB (requer extensão ZIP do PHP).']);
        }
        $path = $file->storeAs('assistant-history/'.$organization, (string) Str::uuid().'.'.$ext, 'local');
        abort_unless(is_string($path), 500);
        try {
            $id = DB::transaction(function () use ($organization, $configuration, $data, $path, $request) {
                DB::table('assistant_configurations')->where('id', $configuration->id)->lockForUpdate()->firstOrFail();
                if (DB::table('assistant_history_imports')->where('organization_id', $organization)->whereIn('state', ['queued', 'processing'])->exists()) {
                    throw ValidationException::withMessages(['archive' => 'Já existe uma importação em andamento.']);
                }

                return DB::table('assistant_history_imports')->insertGetId(['organization_id' => $organization,
                    'assistant_workspace_id' => $configuration->assistant_workspace_id, 'assistant_channel_id' => $configuration->assistant_channel_id,
                    'user_id' => $request->user()->id, 'chat_jid' => $data['group'], 'upload_path' => $path,
                    'state' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
            });
            ImportAssistantHistory::dispatch($id);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            if (isset($id)) {
                DB::table('assistant_history_imports')->where('id', $id)->where('state', 'queued')->update(['state' => 'failed']);
            }
            throw $e;
        }

        return back()->with('success', 'Importação enfileirada. Nenhuma mensagem será enviada.');
    }

    public function analyzeHistory(Request $request, int $message, AssistantAccess $access)
    {
        $organization = $this->organization($request, $access);
        $configuration = $this->configuration($organization);
        abort_unless($configuration && $configuration->enabled && config('assistant.processing_enabled'), 403);
        $row = AssistantMessage::query()->where('organization_id', $organization)
            ->where('assistant_workspace_id', $configuration->assistant_workspace_id)->whereNotNull('assistant_history_import_id')->findOrFail($message);
        abort_unless((int) $row->assistant_channel_id === (int) $configuration->assistant_channel_id && $row->historical_sender && $row->error_code !== 'history_media_missing'
            && $access->group($organization, (int) $configuration->assistant_channel_id, $row->chat_jid), 403);
        if (AssistantMessage::query()->whereKey($row->id)->where('state', 'historical')->update(['state' => 'history_queued']) === 1) {
            try {
                AnalyzeAssistantHistory::dispatch($row->id, $request->user()->id);
            } catch (Throwable $e) {
                $row->update(['state' => 'historical', 'error_code' => 'history_analysis_failed']);
                throw $e;
            }
        }

        return back()->with('success', 'Análise solicitada. Os registros serão disponibilizados para conferência.');
    }

    public function analyzeHistoryBatch(Request $request, AssistantAccess $access)
    {
        $organization = $this->organization($request, $access);
        $configuration = $this->configuration($organization);
        abort_unless($configuration && $configuration->enabled && config('assistant.processing_enabled'), 403);
        $data = $request->validate(['group' => ['required', 'string', 'max:100']]);
        abort_unless($access->group($organization, (int) $configuration->assistant_channel_id, $data['group']), 403);

        // Claim messages in chronological order. A chain preserves ordering across workers.
        $rows = DB::transaction(function () use ($organization, $configuration, $data) {
            $rows = AssistantMessage::query()->where('organization_id', $organization)
                ->where('assistant_workspace_id', $configuration->assistant_workspace_id)
                ->where('assistant_channel_id', $configuration->assistant_channel_id)
                ->where('chat_jid', $data['group'])->whereNotNull('assistant_history_import_id')
                ->whereNotNull('historical_sender')->where(function ($q) {
                    $q->where(function ($q) {
                        $q->where('state', 'historical')->where(function ($q) {
                            $q->whereNull('error_code')->orWhere('error_code', 'history_analysis_failed');
                        });
                    })->orWhere(function ($q) {
                        $q->whereIn('state', ['history_analyzed', 'history_reanalyzed'])->whereExists(function ($q) {
                            $q->selectRaw('1')->from('assistant_records as r')
                                ->whereColumn('r.assistant_message_id', 'assistant_messages.id')->where('r.state', 'pending');
                        })->whereNotExists(function ($q) {
                            $q->selectRaw('1')->from('assistant_records as r')
                                ->whereColumn('r.assistant_message_id', 'assistant_messages.id')->where('r.state', 'posted');
                        });
                    });
                })->orderBy('historical_at')->orderBy('id')->limit(200)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $row->update(['state' => in_array($row->state, ['history_analyzed', 'history_reanalyzed'], true) ? 'history_requeued' : 'history_queued',
                    'error_code' => null]);
            }

            return $rows;
        }, 3);
        if ($rows->isNotEmpty()) {
            try {
                Bus::chain($rows->map(fn ($row) => new AnalyzeAssistantHistory($row->id, $request->user()->id))->all())
                    ->onQueue('assistant')->dispatch();
            } catch (Throwable $e) {
                AssistantMessage::query()->whereIn('id', $rows->pluck('id'))->where('organization_id', $organization)
                    ->whereIn('state', ['history_queued', 'history_requeued'])->update(['state' => 'historical', 'error_code' => 'history_analysis_failed']);
                throw $e;
            }
        }

        return back()->with('success', $rows->count().' mensagem(ns) enfileirada(s) em ordem cronológica.');
    }

    public function applyCatalogPrices(Request $request, AssistantAccess $access, AssistantLedger $ledger)
    {
        $organization = $this->organization($request, $access);
        $config = $this->configuration($organization);
        abort_unless($config, 404);
        $count = $ledger->applyCatalogPrices($organization, (int) $config->assistant_workspace_id, (int) $request->user()->id);

        return back()->with('success', $count.' pedido(s) atualizado(s) com preços vigentes.');
    }

    public function saveCatalog(Request $request, AssistantAccess $access)
    {
        $organization = $this->organization($request, $access);
        $config = $this->configuration($organization);
        abort_unless($config, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'aliases' => ['nullable', 'string', 'max:500'],
            'price_cents' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'effective_from' => ['required_with:price_cents', 'nullable', 'date_format:Y-m-d'],
            'is_active' => ['required', 'boolean'],
        ]);
        $key = AssistantPizzaOrders::key($data['name']);
        if ($key === '' || mb_strlen($key) > 100) {
            throw ValidationException::withMessages(['name' => 'Nome de produto inválido.']);
        }
        $aliases = array_values(array_filter(array_map('trim', explode(',', $data['aliases'] ?? '')), fn ($v) => $v !== ''));
        DB::table('assistant_catalog_items')->updateOrInsert([
            'organization_id' => $organization, 'assistant_workspace_id' => $config->assistant_workspace_id, 'name_key' => $key,
        ], [
            'name' => trim($data['name']), 'aliases' => json_encode($aliases, JSON_THROW_ON_ERROR),
            'unit_price_cents' => $data['price_cents'] ?? null, 'effective_from' => $data['effective_from'] ?? null,
            'is_active' => $data['is_active'], 'updated_at' => now(), 'created_at' => now(),
        ]);

        return back()->with('success', 'Produto salvo no catálogo.');
    }

    public function historyAttachment(Request $request, int $message, AssistantAccess $access, AttachmentStorageService $storage)
    {
        $organization = $this->organization($request, $access);
        $configuration = $this->configuration($organization);
        abort_unless($configuration, 404);
        $row = AssistantMessage::query()->where('organization_id', $organization)
            ->where('assistant_workspace_id', $configuration->assistant_workspace_id)->whereNotNull('assistant_history_import_id')->findOrFail($message);
        $attachment = DB::table('assistant_attachments')->where('organization_id', $organization)
            ->where('assistant_message_id', $row->id)->firstOrFail();

        return $storage->diskFor($attachment->storage_disk)->download($attachment->storage_path,
            'evidencia-'.$row->id.'.'.pathinfo($attachment->storage_path, PATHINFO_EXTENSION),
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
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
            if (count($parts) !== 3 || ! ctype_digit(trim($parts[1])) || (trim($parts[2]) !== '' && ! ctype_digit(trim($parts[2])))) {
                throw ValidationException::withMessages(['items' => 'Use sabor|quantidade|preço em centavos, um por linha.']);
            }
            $candidate['items'][] = ['flavor' => trim($parts[0]), 'quantity' => (int) trim($parts[1]), 'unit_price_cents' => trim($parts[2]) === '' ? null : (int) trim($parts[2])];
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

