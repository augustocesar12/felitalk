<?php

namespace App\Services\DigitalSales;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DigitalPortalAccess
{
    public function hasSession(Request $request): bool
    {
        $session = $request->session()->get('digital_portal');

        if (is_array($session) && isset($session['buyer_link_id'])) {
            $link = DB::table('digital_buyer_links')->where('id', $session['buyer_link_id'])
                ->where('organization_id', $session['organization_id'] ?? null)->whereNull('revoked_at')->first();
            $grant = $link ? DigitalAccessGrant::where('organization_id', $link->organization_id)
                ->find($link->digital_access_grant_id) : null;
            if (! $grant || ! $this->usable($grant)
                || ! hash_equals(mb_strtolower((string) $grant->buyer_email), mb_strtolower((string) ($session['email'] ?? '')))) {
                return false;
            }
        }

        return is_array($session) && isset($session['organization_id'], $session['email'], $session['expires_at'])
            && is_string($session['email']) && filter_var($session['email'], FILTER_VALIDATE_EMAIL)
            && (int) $session['expires_at'] > now()->timestamp;
    }

    public function usable(DigitalAccessGrant $grant): bool
    {
        if (! $grant->isUsable() || ! filter_var($grant->buyer_email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if ($grant->source === 'courtesy') {
            return true;
        }

        return $grant->source === 'purchase' && DigitalOrder::where('organization_id', $grant->organization_id)
            ->whereKey($grant->digital_order_id)->where('status', 'paid')
            ->where('buyer_email', $grant->buyer_email)->exists();
    }

    public function authorize(Request $request, DigitalAccessGrant $grant): void
    {
        abort_unless($this->hasSession($request), 403);
        $session = $request->session()->get('digital_portal');
        abort_unless((int) $session['organization_id'] === (int) $grant->organization_id
            && hash_equals(mb_strtolower((string) $grant->buyer_email), mb_strtolower($session['email'])), 404);
        abort_unless(Organization::where('is_active', true)->whereKey($grant->organization_id)->exists(), 403);
        abort_unless($this->usable($grant), 410);
    }
}
