<?php

namespace App\Services\DigitalSales;

use App\Models\DigitalAccessGrant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DigitalBuyerLink
{
    public function issue(DigitalAccessGrant $grant): string
    {
        abort_unless(app(DigitalPortalAccess::class)->usable($grant), 410);
        $token = Str::random(64);
        DB::table('digital_buyer_links')->insert([
            'organization_id' => $grant->organization_id,
            'digital_access_grant_id' => $grant->id,
            'token_hash' => hash('sha256', $token),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return route('digital-portal.direct').'#'.$token;
    }
}
