<?php

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use App\Models\AssistantRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AssistantLedger
{
    public function scope(int $organization, int $workspace): Builder
    {
        return AssistantRecord::query()->where('organization_id', $organization)->where('assistant_workspace_id', $workspace);
    }

    public function ingest(AssistantMessage $message, array $candidates, bool $trusted, bool $reclassify = false): int
    {
        return DB::transaction(function () use ($message, $candidates, $trusted, $reclassify): int {
            DB::table('assistant_workspaces')->where('id', $message->assistant_workspace_id)->where('organization_id', $message->organization_id)->lockForUpdate()->firstOrFail();
            $posted = 0;
            if ($reclassify && $trusted && $candidates === [] && app(AssistantPizzaOrders::class)->isInstruction(AssistantPizzaOrders::key((string) $message->body))) {
                foreach (AssistantRecord::query()->where('assistant_message_id', $message->id)->where('state', 'pending')->get() as $old) {
                    $this->systemRevision($old, ['state' => 'void']);
                }
            }
            if ($reclassify && $trusted && $candidates !== []) {
                foreach (AssistantRecord::query()->where('assistant_message_id', $message->id)->where('state', 'pending')
                    ->where('ordinal', '>=', count($candidates))->get() as $old) {
                    $this->systemRevision($old, ['state' => 'void']);
                }
            }
            foreach (array_slice($candidates, 0, 20) as $ordinal => $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }
                $attributes = $this->candidate((int) $message->organization_id, (int) $message->assistant_workspace_id, $candidate, $trusted, null, $message);
                $record = AssistantRecord::query()->firstOrCreate(['assistant_message_id' => $message->id, 'ordinal' => $ordinal], [
                    'organization_id' => $message->organization_id, 'assistant_workspace_id' => $message->assistant_workspace_id, ...$attributes,
                ]);
                if ($reclassify && $trusted && $record->state === 'pending' && $attributes['state'] === 'posted') {
                    $this->systemRevision($record, $attributes);
                }
                $posted += $record->state === 'posted' ? 1 : 0;
            }

            return $posted;
        }, 3);
    }

    public function candidate(int $organization, int $workspace, array $input, bool $trusted, ?int $exclude = null, ?AssistantMessage $message = null): array
    {
        $kind = is_string($input['kind'] ?? null) ? $input['kind'] : 'note';
        $subject = is_string($input['subject'] ?? null) ? mb_substr(trim($input['subject']), 0, 150) : null;
        $amount = $this->positive($input['amount_cents'] ?? null, 100000000);
        $quantity = null;
        $related = null;
        $details = ['description' => is_string($input['description'] ?? null) ? mb_substr($input['description'], 0, 500) : ''];
        $valid = filled($subject);
        if ($kind === 'order') {
            $items = $input['items'] ?? [];
            $normalized = [];
            $amount = 0;
            $quantity = 0;
            $unpriced = false;
            if (! is_array($items) || $items === [] || count($items) > 30) {
                $valid = false;
            } else {
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        $valid = false;
                        break;
                    }
                    $flavor = is_string($item['flavor'] ?? null) ? mb_substr(trim($item['flavor']), 0, 100) : '';
                    $qty = $this->positive($item['quantity'] ?? null, 10000);
                    $price = $this->positive($item['unit_price_cents'] ?? null, 1000000);
                    if (! $price && $message) {
                        $price = app(AssistantPizzaOrders::class)->price($organization, $workspace, $flavor,
                            $message->assistant_history_import_id ? $message->historical_at : $message->created_at);
                    }
                    if ($flavor === '' || ! $qty) {
                        $valid = false;
                        break;
                    }
                    $quantity += $qty;
                    if ($price === null) {
                        $unpriced = true;
                    } else {
                        $amount += $qty * $price;
                    }
                    if ($amount > 100000000 || $quantity > 10000) {
                        $valid = false;
                        break;
                    }
                    $normalized[] = ['flavor' => mb_strtolower($flavor), 'quantity' => $qty, 'unit_price_cents' => $price];
                }
            }
            $details['items'] = $normalized;
            $details['price_pending'] = $unpriced;
            if ($unpriced) {
                $amount = null;
            }
        } elseif ($kind === 'roster') {
            $entries = $input['entries'] ?? [];
            $valid = $valid && is_array($entries) && count($entries) > 0 && count($entries) <= 200;
            $details['entries'] = [];
            if ($valid) {
                foreach ($entries as $entry) {
                    $name = is_string($entry['subject'] ?? null) ? trim($entry['subject']) : '';
                    $qty = $this->positive($entry['quantity'] ?? null, 50);
                    if ($name === '' || mb_strlen($name) > 100 || ! $qty) {
                        $valid = false;
                        break;
                    }
                    $details['entries'][] = ['subject' => $name, 'quantity' => $qty];
                }
            }
            $details['stated_total'] = $this->positive($input['stated_total'] ?? null, 10000);
            $amount = null;
        } elseif ($kind === 'payment_reported') {
            $valid = $valid && $amount !== null;
            $target = $this->scope($organization, $workspace)->where('kind', 'order')->where('state', 'posted');
            if ($reference = $this->positive($input['reference_id'] ?? null, PHP_INT_MAX)) {
                $target->whereKey($reference);
            } elseif ($subject) {
                $target->where('subject', $subject);
            } else {
                $valid = false;
            }
            $matches = $valid ? $target->limit(2)->get() : collect();
            if ($matches->count() !== 1) {
                $valid = false;
            } else {
                $order = $matches->first();
                $related = $order->id;
                $subject = $order->subject;
                $reports = $this->scope($organization, $workspace)->where(['kind' => 'payment_reported', 'state' => 'posted', 'related_record_id' => $related])->when($exclude !== null, fn ($q) => $q->where('id', '!=', $exclude));
                if ($reports->where('amount_cents', $amount)->exists() || $amount > $order->amount_cents - (int) $this->scope($organization, $workspace)
                    ->where(['kind' => 'payment_reported', 'state' => 'posted', 'related_record_id' => $related])->when($exclude !== null, fn ($q) => $q->where('id', '!=', $exclude))->sum('amount_cents')) {
                    $valid = false;
                }
            }
        } elseif ($kind === 'expense') {
            $payer = $input['payer'] ?? null;
            $details['payer'] = in_array($payer, ['member', 'organization', 'unpaid'], true) ? $payer : null;
            $details['member'] = is_string($input['member'] ?? null) ? mb_substr(trim($input['member']), 0, 150) : null;
            $valid = $valid && $amount !== null && $details['payer'] !== null
                && ($details['payer'] !== 'member' || filled($details['member']));
            $details['supplier_paid'] = ($input['supplier_paid'] ?? false) === true && $details['payer'] !== 'unpaid';
            if ($details['payer'] === 'member' && ! $details['supplier_paid']) {
                $valid = false;
            }
        } else {
            // AI cannot certify payments, settle suppliers/reimbursements, or correct a record.
            $kind = 'note';
            $valid = false;
        }
        if (! $valid || ! $trusted) {
            $details['candidate'] = array_intersect_key($input, array_flip(['kind', 'subject', 'items', 'amount_cents', 'reference_id', 'payer', 'supplier_paid', 'member', 'description']));
        }

        return ['kind' => $kind, 'state' => $trusted && $valid ? 'posted' : 'pending', 'subject' => $subject,
            'amount_cents' => $amount, 'quantity' => $quantity, 'related_record_id' => $related, 'details' => $details];
    }

    private function positive(mixed $value, int $max): ?int
    {
        return is_int($value) && $value > 0 && $value <= $max ? $value : null;
    }

    public function confirm(AssistantMessage $message, string $action, int $id): string
    {
        return DB::transaction(function () use ($message, $action, $id): string {
            DB::table('assistant_workspaces')->where('id', $message->assistant_workspace_id)->where('organization_id', $message->organization_id)->lockForUpdate()->firstOrFail();
            $record = $this->scope((int) $message->organization_id, (int) $message->assistant_workspace_id)->whereKey($id)->where('state', 'posted')->first();
            if (! $record) {
                return 'Registro não encontrado nesta operação.';
            }
            $kind = match ($action) {
                'conferir' => 'payment_verified',
                'fornecedor pago' => 'supplier_paid',
                'reembolsar' => 'reimbursement_paid',
                default => throw new InvalidArgumentException('Comando inválido.'),
            };
            if (($kind === 'payment_verified' && $record->kind !== 'payment_reported')
                || ($kind !== 'payment_verified' && $record->kind !== 'expense')
                || ($kind === 'supplier_paid' && data_get($record->details, 'supplier_paid'))
                || ($kind === 'reimbursement_paid' && (data_get($record->details, 'payer') !== 'member' || ! data_get($record->details, 'supplier_paid')))
                || ! $record->amount_cents) {
                return 'Registro incompatível com a confirmação solicitada.';
            }
            $exists = $this->scope((int) $message->organization_id, (int) $message->assistant_workspace_id)
                ->where(['kind' => $kind, 'related_record_id' => $record->id, 'state' => 'posted'])->exists();
            if ($exists) {
                return 'Esta confirmação já foi registrada.';
            }
            AssistantRecord::query()->firstOrCreate(['assistant_message_id' => $message->id, 'ordinal' => 0], [
                'organization_id' => $message->organization_id, 'assistant_workspace_id' => $message->assistant_workspace_id,
                'kind' => $kind, 'state' => 'posted', 'related_record_id' => $record->id, 'subject' => $record->subject,
                'amount_cents' => $record->amount_cents,
            ]);

            return 'Confirmação registrada. Consulte o painel para detalhes.';
        }, 3);
    }

    public function review(int $organization, int $workspace, int $recordId, int $userId, string $action, string $reason, array $candidate): bool
    {
        return DB::transaction(function () use ($organization, $workspace, $recordId, $userId, $action, $reason, $candidate): bool {
            DB::table('assistant_workspaces')->where('organization_id', $organization)->where('id', $workspace)->lockForUpdate()->firstOrFail();
            $record = $this->scope($organization, $workspace)->whereKey($recordId)->lockForUpdate()->firstOrFail();
            $before = $record->getAttributes();
            if (in_array($action, ['verify_payment', 'pay_supplier', 'reimburse'], true)) {
                $kind = match ($action) {
                    'verify_payment' => 'payment_verified', 'pay_supplier' => 'supplier_paid', 'reimburse' => 'reimbursement_paid',
                };
                if ($record->state !== 'posted' || ! $record->amount_cents
                    || ($kind === 'payment_verified' && $record->kind !== 'payment_reported')
                    || ($kind !== 'payment_verified' && $record->kind !== 'expense')
                    || ($kind === 'supplier_paid' && data_get($record->details, 'supplier_paid'))
                    || ($kind === 'reimbursement_paid' && (data_get($record->details, 'payer') !== 'member' || ! data_get($record->details, 'supplier_paid')))
                    || $this->scope($organization, $workspace)->where(['related_record_id' => $record->id, 'kind' => $kind, 'state' => 'posted'])->exists()) {
                    return false;
                }
                $new = AssistantRecord::query()->create([
                    'organization_id' => $organization, 'assistant_workspace_id' => $workspace,
                    'assistant_message_id' => $record->assistant_message_id,
                    'ordinal' => 1 + (int) AssistantRecord::query()->where('assistant_message_id', $record->assistant_message_id)->max('ordinal'),
                    'kind' => $kind, 'state' => 'posted', 'subject' => $record->subject,
                    'related_record_id' => $record->id, 'amount_cents' => $record->amount_cents,
                ]);
                $this->revision($new, [], $userId, $reason);

                return true;
            }
            if (! in_array($record->kind, ['order', 'expense', 'payment_reported', 'note'], true) || $record->state === 'void'
                || $this->scope($organization, $workspace)->where('related_record_id', $record->id)->where('state', 'posted')->exists()) {
                return false;
            }
            if ($action === 'void') {
                $record->update(['state' => 'void']);
            } elseif ($action === 'save') {
                $attributes = $this->candidate($organization, $workspace, $candidate, true, $record->id);
                if ($attributes['state'] !== 'posted') {
                    return false;
                }
                $record->update($attributes);
            } else {
                return false;
            }
            $this->revision($record, $before, $userId, $reason);

            return true;
        }, 3);
    }

    private function systemRevision(AssistantRecord $record, array $attributes): void
    {
        $before = $record->getAttributes();
        $record->update($attributes);
        DB::table('assistant_record_revisions')->insert([
            'organization_id' => $record->organization_id, 'assistant_record_id' => $record->id,
            'actor' => 'system:history-reclassification', 'reason' => 'Reclassificação conservadora do histórico',
            'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($record->getAttributes(), JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function revision(AssistantRecord $record, array $before, int $userId, string $reason): void
    {
        DB::table('assistant_record_revisions')->insert([
            'organization_id' => $record->organization_id, 'assistant_record_id' => $record->id,
            'actor' => 'user:'.$userId, 'reason' => $reason,
            'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($record->getAttributes(), JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function applyCatalogPrices(int $organization, int $workspace, int $user): int
    {
        return DB::transaction(function () use ($organization, $workspace, $user) {
            DB::table('assistant_workspaces')->where('organization_id', $organization)->where('id', $workspace)->lockForUpdate()->firstOrFail();
            $count = 0;
            $catalog = app(AssistantPizzaOrders::class);
            foreach ($this->scope($organization, $workspace)->where('kind', 'order')->where('state', 'posted')
                ->whereNull('amount_cents')->get() as $record) {
                // Do not change amounts once related financial records exist.
                if ($this->scope($organization, $workspace)->where('related_record_id', $record->id)->where('state', 'posted')->exists()) {
                    continue;
                }
                $message = AssistantMessage::query()->where('organization_id', $organization)
                    ->where('assistant_workspace_id', $workspace)->find($record->assistant_message_id);
                if (! $message) {
                    continue;
                }
                $date = $message->assistant_history_import_id ? $message->historical_at : $message->created_at;
                $details = $record->details ?? [];
                $items = $details['items'] ?? [];
                $total = 0;
                $complete = $items !== [];
                foreach ($items as &$item) {
                    $price = $item['unit_price_cents'] ?? $catalog->price($organization, $workspace, $item['flavor'], $date);
                    if (! $price || empty($item['quantity'])) {
                        $complete = false;
                        break;
                    }
                    $item['unit_price_cents'] = $price;
                    $total += $price * $item['quantity'];
                }
                unset($item);
                if (! $complete || $total > 100000000) {
                    continue;
                }
                $before = $record->getAttributes();
                $details['items'] = $items;
                $details['price_pending'] = false;
                $record->update(['amount_cents' => $total, 'details' => $details]);
                $this->revision($record, $before, $user, 'Aplicação de preços vigentes do catálogo');
                $count++;
            }

            return $count;
        }, 3);
    }

    private function rosterComparisons(int $organization, int $workspace): array
    {
        $result = [];
        foreach ($this->scope($organization, $workspace)->where('kind', 'roster')->where('state', 'posted')->latest('id')->limit(20)->get() as $roster) {
            $message = AssistantMessage::query()->where('organization_id', $organization)
                ->where('assistant_workspace_id', $workspace)->find($roster->assistant_message_id);
            if (! $message) {
                continue;
            }
            $messages = AssistantMessage::query()->select('id')->where('organization_id', $organization)
                ->where('assistant_workspace_id', $workspace)->where('assistant_channel_id', $message->assistant_channel_id)
                ->where('chat_jid', $message->chat_jid);
            $orders = $this->scope($organization, $workspace)->where('kind', 'order')->where('state', 'posted')
                ->whereIn('assistant_message_id', $messages)->get(['subject', 'quantity']);
            $byName = $orders->groupBy(fn ($order) => AssistantPizzaOrders::key((string) $order->subject));
            $entries = $roster->details['entries'] ?? [];
            $names = collect($entries)->countBy(fn ($entry) => AssistantPizzaOrders::key($entry['subject']));
            $lines = [];
            foreach ($entries as $entry) {
                $key = AssistantPizzaOrders::key($entry['subject']);
                $ambiguous = ($names[$key] ?? 0) > 1;
                $lines[] = [...$entry, 'matched' => $ambiguous ? null : (int) ($byName->get($key)?->sum('quantity') ?? 0)];
            }
            $result[] = ['id' => $roster->id, 'message_id' => $message->id, 'entries' => $lines,
                'total' => array_sum(array_column($entries, 'quantity')), 'stated_total' => $roster->details['stated_total'] ?? null];
        }

        return $result;
    }

    public function summary(int $organization, int $workspace): array
    {
        $scope = $this->scope($organization, $workspace);
        $posted = (clone $scope)->where('state', 'posted');
        $totals = (clone $posted)->selectRaw('kind, SUM(amount_cents) AS total')->groupBy('kind')->pluck('total', 'kind');
        $orders = (clone $posted)->where('kind', 'order')->get(['details', 'quantity']);
        $flavors = [];
        $reimbursement = 0;
        foreach ($orders as $order) {
            foreach (($order->details['items'] ?? []) as $item) {
                $flavors[$item['flavor']] = ($flavors[$item['flavor']] ?? 0) + (int) $item['quantity'];
            }
        }
        foreach ((clone $posted)->where('kind', 'expense')->get() as $expense) {
            if (data_get($expense->details, 'payer') === 'member' && data_get($expense->details, 'supplier_paid')) {
                $reimbursement += $expense->amount_cents;
            }
        }

        return [
            'quantity' => $orders->sum('quantity'), 'flavors' => $flavors,
            'rosters' => $this->rosterComparisons($organization, $workspace),
            'unpriced_orders' => $orders->filter(fn ($order) => data_get($order->details, 'price_pending', false))->count(),
            'orders' => (int) ($totals['order'] ?? 0), 'reported' => (int) ($totals['payment_reported'] ?? 0),
            'verified' => (int) ($totals['payment_verified'] ?? 0), 'expenses' => (int) ($totals['expense'] ?? 0),
            'receivable' => max(0, (int) ($totals['order'] ?? 0) - (int) ($totals['payment_verified'] ?? 0)),
            'reimbursement' => max(0, $reimbursement - (int) ($totals['reimbursement_paid'] ?? 0)),
            'pending' => (clone $scope)->where('state', 'pending')->count(),
        ];
    }

    public function report(int $organization, int $workspace): string
    {
        $data = $this->summary($organization, $workspace);
        $money = static fn ($cents) => 'R$ '.number_format($cents / 100, 2, ',', '.');

        // Group response contains totals only, no customer/member identities, account details or individual balances.
        return implode("\n", [
            'Resumo da operação', 'Pizzas: '.$data['quantity'], 'Pedidos: '.$money($data['orders']),
            'Pagamentos informados: '.$money($data['reported']), 'Conferidos: '.$money($data['verified']),
            'A receber (não conferido): '.$money($data['receivable']), 'Despesas: '.$money($data['expenses']),
            'Pendências de registro: '.$data['pending'],
        ]);
    }
}

