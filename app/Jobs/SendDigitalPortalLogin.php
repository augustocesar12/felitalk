<?php

namespace App\Jobs;

use App\Models\DigitalAccessGrant;
use App\Services\DigitalSales\DigitalBuyerIdentity;
use App\Services\DigitalSales\DigitalPortalAccess;
use App\Services\Mail\InstanceMailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendDigitalPortalLogin implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $organizationId, public string $email) {}

    public function handle(InstanceMailService $mail): void
    {
        if (app(DigitalBuyerIdentity::class)->account($this->organizationId, $this->email)) {
            return;
        }
        $exists = DigitalAccessGrant::where('organization_id', $this->organizationId)
            ->where('buyer_email', $this->email)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get()
            ->contains(fn ($grant) => app(DigitalPortalAccess::class)->usable($grant));
        if (! $exists) {
            return;
        }
        $token = Str::random(64);
        DB::table('digital_portal_tokens')->insert([
            'organization_id' => $this->organizationId, 'buyer_email' => $this->email,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(15),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = route('digital-portal.confirm', ['token' => $token]);
        try {
            $mail->sendDigitalRecipient(
                $this->organizationId, $this->email, $this->email, 'Acesso aos seus materiais digitais',
                view('emails.digital-portal-login', ['url' => $url])->render(),
            );
        } catch (Throwable $exception) {
            DB::table('digital_portal_tokens')->where('organization_id', $this->organizationId)
                ->where('token_hash', hash('sha256', $token))->delete();
            throw $exception;
        }
    }
}
