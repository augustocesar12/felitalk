<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\SubscriptionInvoice;
use Illuminate\Support\Facades\URL;

final class CustomerBillingSnapshotService
{
    public function for(Organization $organization): array
    {
        if ($organization->usesLegacyLocalLicensing()) {
            return $this->localInvoices($organization);
        }

        $organization->loadMissing('license');
        $license = $organization->license;
        $billing = data_get($license?->snapshot, 'billing');
        if (! is_array($billing) || ! is_array($billing['charges'] ?? null)) {
            return ['charges' => [], 'pending_count' => 0, 'synced_at' => null, 'available' => false];
        }

        $charges = collect($billing['charges'])->filter(fn ($row) => is_array($row))
            ->take(12)
            ->map(fn (array $row) => [
                'number' => 'ERPRO-'.(int) ($row['id'] ?? 0),
                'description' => (string) ($row['description'] ?? 'Licença FeliTalk'),
                'status' => $this->status((string) ($row['status'] ?? '')),
                'amount_cents' => max(0, (int) ($row['amount_cents'] ?? 0)),
                'due_date' => $this->date($row['due_date'] ?? null),
                'payment_url' => $this->safeAsaasUrl($row['payment_url'] ?? null),
            ])->values()->all();

        return [
            'charges' => $charges,
            'pending_count' => $this->pendingCountFor($organization),
            'synced_at' => $billing['synced_at'] ?? null,
            'available' => true,
        ];
    }

    public function pendingCountFor(Organization $organization): int
    {
        if ($organization->usesLegacyLocalLicensing()) {
            return SubscriptionInvoice::query()
                ->whereHas('subscription', fn ($query) => $query->where('organization_id', $organization->id))
                ->where('status', 'pending')
                ->count();
        }

        $organization->loadMissing('license');

        return max(0, (int) data_get($organization->license?->snapshot, 'billing.pending_count', 0));
    }

    private function localInvoices(Organization $organization): array
    {
        $query = SubscriptionInvoice::query()->whereHas(
            'subscription', fn ($query) => $query->where('organization_id', $organization->id)
        );
        $charges = (clone $query)
            ->whereIn('status', ['pending', 'paid', 'expired', 'canceled'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('id')->limit(12)->get()
            ->map(fn (SubscriptionInvoice $invoice) => [
                'number' => $invoice->number,
                'description' => 'Assinatura FeliTalk',
                'status' => $this->status($invoice->status),
                'amount_cents' => (int) $invoice->amount,
                'due_date' => $invoice->due_at?->toDateString(),
                'payment_url' => URL::temporarySignedRoute('billing.pay', now()->addDays(10), ['invoice' => $invoice]),
            ])->all();

        return [
            'charges' => $charges,
            'pending_count' => $this->pendingCountFor($organization),
            'synced_at' => null,
            'available' => true,
        ];
    }

    private function status(string $status): string
    {
        return match ($status) {
            'PENDING', 'pending' => 'pending',
            'OVERDUE', 'expired' => 'overdue',
            'RECEIVED', 'CONFIRMED', 'paid' => 'paid',
            'CANCELLED', 'canceled' => 'canceled',
            'REFUNDED', 'refunded' => 'refunded',
            default => 'unknown',
        };
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    private function safeAsaasUrl(mixed $url): ?string
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'asaas.com' || str_ends_with($host, '.asaas.com') ? $url : null;
    }
}
