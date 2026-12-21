<?php

namespace App\Services\DigitalSales;

use App\Models\Conversation;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalBuyerAccount;
use App\Models\DigitalOrder;
use App\Models\Organization;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DigitalBuyerIdentity
{
    public function enabled(int $organization): bool
    {
        return in_array($organization, array_map('intval', explode(',', (string) config('digital_sales.buyer_password_organizations'))), true);
    }

    public function account(int $organization, string $email): ?DigitalBuyerAccount
    {
        return DigitalBuyerAccount::where('organization_id', $organization)->where('email', mb_strtolower(trim($email)))->first();
    }

    // Only bind a recovery destination established by a paid WhatsApp conversation.
    public function recoveryDestination(DigitalAccessGrant $grant): ?array
    {
        if ($grant->source !== 'purchase' || ! app(DigitalPortalAccess::class)->usable($grant)) {
            return null;
        }
        $order = DigitalOrder::where('organization_id', $grant->organization_id)->find($grant->digital_order_id);
        $conversation = $order?->conversation_id ? Conversation::where('organization_id', $grant->organization_id)
            ->with(['contact', 'whatsappInstance'])->find($order->conversation_id) : null;
        $phone = PhoneNumber::normalize($order?->buyer_phone);
        $instance = $conversation?->whatsappInstance;
        if (! $conversation || $conversation->origin !== 'whatsapp' || ! $instance || ! $instance->isEvolutionProvider()
            || (int) $instance->organization_id !== (int) $grant->organization_id
            || (int) $conversation->contact?->organization_id !== (int) $grant->organization_id
            || ! PhoneNumber::isValid($phone) || $phone !== PhoneNumber::normalize($conversation->contact?->phone)) {
            return null;
        }
        $orders = DigitalOrder::where('organization_id', $grant->organization_id)->where('buyer_email', $grant->buyer_email)
            ->where('status', 'paid')->get();
        if ($orders->contains(fn ($item) => PhoneNumber::normalize($item->buyer_phone) !== $phone)) {
            return null;
        }

        return ['phone' => $phone, 'whatsapp_instance_id' => $instance->id];
    }

    public function activationGrant(int $linkId, int $organization, string $email, bool $lock = false): ?DigitalAccessGrant
    {
        $query = DB::table('digital_buyer_links')->where('id', $linkId)->where('organization_id', $organization)
            ->whereNull('revoked_at')->whereNull('activated_at')->where('created_at', '>', now()->subHours(24));
        $link = ($lock ? $query->lockForUpdate() : $query)->first();
        $grant = $link ? DigitalAccessGrant::where('organization_id', $organization)->find($link->digital_access_grant_id) : null;

        return $grant && hash_equals(mb_strtolower((string) $grant->buyer_email), $email)
            && $this->recoveryDestination($grant) ? $grant : null;
    }

    public function activate(int $link, int $organization, string $email, string $password): ?DigitalBuyerAccount
    {
        return DB::transaction(function () use ($link, $organization, $email, $password) {
            if (! $this->enabled($organization) || ! Organization::whereKey($organization)->where('is_active', true)->lockForUpdate()->first()
                || $this->account($organization, $email)) {
                return null;
            }
            $grant = $this->activationGrant($link, $organization, $email, true);
            $destination = $grant ? $this->recoveryDestination($grant) : null;
            if (! $destination) {
                return null;
            }
            $account = DigitalBuyerAccount::create([
                'organization_id' => $organization, 'email' => $email,
                ...$destination, 'password' => Hash::driver('argon2id')->make($password), 'session_version' => 1,
            ]);
            DB::table('digital_buyer_links')->where('id', $link)->update(['activated_at' => now()]);
            DB::table('digital_portal_tokens')->where('organization_id', $organization)->where('buyer_email', $email)
                ->whereNull('used_at')->update(['used_at' => now()]);

            return $account;
        });
    }

    public function startSession(Request $request, DigitalBuyerAccount $account): void
    {
        $request->session()->regenerate();
        $request->session()->forget('digital_buyer_activation');
        $request->session()->put('digital_portal', [
            'organization_id' => $account->organization_id,
            'email' => $account->email,
            'buyer_account_id' => $account->id,
            'buyer_session_version' => (int) $account->session_version,
            'expires_at' => now()->addMinutes(max(1, (int) config('digital_sales.portal_session_minutes')))->timestamp,
        ]);
    }
}
