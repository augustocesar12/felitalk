<?php

namespace App\Jobs;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

class SendDigitalAccessEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        Cache::lock('digital-email:'.$this->orderId, 90)->block(5, function () {
            $order = DigitalOrder::findOrFail($this->orderId);
            if ($order->status !== 'paid' || $order->access_email_sent_at) {
                return;
            }
            $grants = DigitalAccessGrant::where('organization_id', $order->organization_id)
                ->where('digital_order_id', $order->id)->whereNull('revoked_at')->get();
            if ($grants->isEmpty()) {
                return;
            }
            $links = $grants->map(fn ($grant) => URL::temporarySignedRoute('digital-sales.download',
                now()->addMinutes(max(1, (int) config('digital_sales.download_link_minutes'))),
                ['grant' => $grant->public_id]))->all();
            Mail::send('emails.digital-access', ['order' => $order, 'links' => $links], function ($message) use ($order) {
                $message->to($order->buyer_email)->subject('Acesso aos seus materiais digitais');
            });
            $order->update(['access_email_sent_at' => now()]);
        });
    }
}
