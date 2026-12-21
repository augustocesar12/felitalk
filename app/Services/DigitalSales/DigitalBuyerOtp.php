<?php

namespace App\Services\DigitalSales;

use App\Jobs\SendDigitalBuyerOtp;
use App\Models\DigitalBuyerAccount;
use App\Models\WhatsappInstance;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DigitalBuyerOtp
{
    public const MINUTES = 15;

    public const REQUESTS = 5;

    public const WINDOW_MINUTES = 30;

    public const ATTEMPTS = 5;

    public function request(DigitalBuyerAccount $account): ?int
    {
        return DB::transaction(function () use ($account) {
            DigitalBuyerAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $query = DB::table('digital_buyer_otps')->where('digital_buyer_account_id', $account->id);
            if ((clone $query)->where('created_at', '>', now()->subMinutes(self::WINDOW_MINUTES))->count() >= self::REQUESTS
                || (clone $query)->where('created_at', '>', now()->subMinute())->exists()) {
                return null;
            }
            (clone $query)->whereNull('used_at')->update(['used_at' => now()]);

            return DB::table('digital_buyer_otps')->insertGetId([
                'digital_buyer_account_id' => $account->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function digest(int $id, string $code): string
    {
        return hash_hmac('sha256', $id.':'.$code, (string) config('app.key'));
    }

    // An Evolution linked-device echo must not open a ticket or persist the OTP.
    public function matchesEcho(WhatsappInstance $instance, array $message): bool
    {
        $body = $message['body'] ?? null;
        if (! is_string($body) || ! preg_match('/Código: (\d{6})/', $body, $matches)
            || ! hash_equals(SendDigitalBuyerOtp::message($matches[1]), $body)) {
            return false;
        }
        $accounts = DigitalBuyerAccount::where('organization_id', $instance->organization_id)
            ->where('whatsapp_instance_id', $instance->id)->where('phone', PhoneNumber::normalize($message['phone'] ?? null))->pluck('id');

        return DB::table('digital_buyer_otps')->whereIn('digital_buyer_account_id', $accounts)
            ->whereNotNull('code_hash')->where('created_at', '>', now()->subDays(7))->get()
            ->contains(fn ($row) => hash_equals($row->code_hash, $this->digest($row->id, $matches[1])));
    }

    public function reset(DigitalBuyerAccount $account, string $code, string $password): bool
    {
        return DB::transaction(function () use ($account, $code, $password) {
            $account = DigitalBuyerAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $otp = DB::table('digital_buyer_otps')->where('digital_buyer_account_id', $account->id)
                ->whereNull('used_at')->whereNotNull('sent_at')->where('expires_at', '>', now())->latest('id')->lockForUpdate()->first();
            if (! $otp || $otp->attempts >= self::ATTEMPTS) {
                return false;
            }
            if (! hash_equals($otp->code_hash, $this->digest($otp->id, $code))) {
                DB::table('digital_buyer_otps')->where('id', $otp->id)->increment('attempts');

                return false;
            }
            $account->update(['password' => Hash::driver('argon2id')->make($password), 'session_version' => $account->session_version + 1]);
            DB::table('digital_buyer_otps')->where('digital_buyer_account_id', $account->id)->whereNull('used_at')->update(['used_at' => now()]);

            return true;
        });
    }
}
