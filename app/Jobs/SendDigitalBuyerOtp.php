<?php

namespace App\Jobs;

use App\Models\DigitalBuyerAccount;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\DigitalSales\DigitalBuyerOtp;
use App\Services\WhatsApp\EvolutionGoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendDigitalBuyerOtp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $organizationId, public int $accountId, public int $otpId) {}

    public function handle(DigitalBuyerOtp $otp, EvolutionGoService $whatsapp): void
    {
        $account = DigitalBuyerAccount::where('organization_id', $this->organizationId)->find($this->accountId);
        if (! $account || ! Organization::whereKey($this->organizationId)->where('is_active', true)->exists()) {
            return;
        }
        $instance = WhatsappInstance::where('organization_id', $this->organizationId)->find($account->whatsapp_instance_id);
        if (! $instance || ! $instance->isEvolutionProvider() || ! $instance->canSendOutboundMessages() || $instance->status !== 'connected') {
            return;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $query = DB::table('digital_buyer_otps')->where('id', $this->otpId)->where('digital_buyer_account_id', $account->id);
        if (! (clone $query)->whereNull('used_at')->whereNull('code_hash')
            ->where('created_at', '>', now()->subMinutes(DigitalBuyerOtp::MINUTES))
            ->update(['code_hash' => $otp->digest($this->otpId, $code), 'expires_at' => now()->addMinutes(DigitalBuyerOtp::MINUTES)])) {
            return;
        }
        try {
            $result = $whatsapp->sendText($instance, $account->phone, self::message($code));
            if ($result['ok'] ?? false) {
                (clone $query)->whereNull('used_at')->update(['sent_at' => now()]);

                return;
            }
        } catch (Throwable) {
            // Never write OTP or provider response into application logs.
        }
        (clone $query)->whereNull('used_at')->update(['used_at' => now()]);
        Log::warning('Digital buyer OTP delivery failed', ['organization_id' => $this->organizationId, 'otp_id' => $this->otpId]);
    }

    public static function message(string $code): string
    {
        return "FeliTalk | Código de recuperação de materiais\n\nCódigo: ".$code."\nVálido por 15 minutos. Não compartilhe este código.";
    }
}
