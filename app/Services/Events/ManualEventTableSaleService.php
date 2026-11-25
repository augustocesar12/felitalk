<?php

namespace App\Services\Events;

use App\Models\Department;
use App\Models\Event;
use App\Models\EventManualSale;
use App\Models\EventTable;
use App\Models\EventTableActivity;
use App\Models\EventTableLock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ManualEventTableSaleService
{
    public function sell(Event $event, EventTable $table, Department $department, User $actor, array $data): EventManualSale
    {
        if ($actor->organization_id !== $event->organization_id
            || $table->organization_id !== $event->organization_id
            || $table->event_id !== $event->id
            || $department->organization_id !== $event->organization_id
            || ! $actor->hasFeature('events')
            || ! $actor->canAccessManualEventSales($department->id)
            || ! $event->authorizesDepartment($department)) {
            throw new RuntimeException('Venda manual não autorizada para este evento.');
        }

        return DB::transaction(function () use ($event, $table, $department, $actor, $data) {
            $event = Event::query()->whereKey($event->id)->where('organization_id', $actor->organization_id)
                ->lockForUpdate()->firstOrFail();
            $table = EventTable::query()->whereKey($table->id)->where('event_id', $event->id)
                ->where('organization_id', $event->organization_id)->lockForUpdate()->firstOrFail();
            if (! $event->salesAreOpen() || ! $event->authorizesDepartment($department)
                || ! $table->is_active || $table->is_blocked
                || $table->sold_payment_id || $table->manual_sale_id) {
                throw new RuntimeException('A mesa não está disponível para venda manual.');
            }
            EventTableLock::query()->where('event_table_id', $table->id)
                ->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])
                ->where('expires_at', '<=', now())->update([
                    'status' => EventTableLock::STATUS_RELEASED, 'released_at' => now(),
                    'release_reason' => 'expired_before_manual_sale',
                ]);
            if (EventTableLock::query()->where('event_table_id', $table->id)
                ->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])
                ->where('expires_at', '>', now())->exists()) {
                throw new RuntimeException('A mesa está reservada em outro carrinho.');
            }
            $amount = $table->loadMissing('sector')->price();
            if ($amount < 1) {
                throw new RuntimeException('A mesa está sem preço válido.');
            }
            $soldAt = now();
            $sale = EventManualSale::query()->create([
                'organization_id' => $event->organization_id,
                'event_id' => $event->id,
                'department_id' => $department->id,
                'event_table_id' => $table->id,
                'sold_by' => $actor->id,
                'payment_method' => $data['payment_method'],
                'payment_reference' => $data['payment_reference'] ?? null,
                'amount' => $amount,
                'currency' => 'BRL',
                'buyer_name' => trim($data['buyer_name']),
                'buyer_phone' => $data['buyer_phone'] ?? null,
                'notes' => $data['notes'] ?? null,
                'sold_at' => $soldAt,
            ]);
            $table->forceFill(['manual_sale_id' => $sale->id, 'sold_at' => $soldAt])->save();
            EventTableActivity::query()->create([
                'organization_id' => $event->organization_id, 'event_id' => $event->id,
                'event_table_id' => $table->id, 'user_id' => $actor->id,
                'action' => 'manual_sale_confirmed', 'manual_sale_id' => $sale->id,
                'before_state' => ['status' => 'available'],
                'after_state' => ['status' => 'sold', 'amount' => $amount,
                    'payment_method' => $sale->payment_method],
                'created_at' => $soldAt,
            ]);

            return $sale;
        }, 3);
    }
}
