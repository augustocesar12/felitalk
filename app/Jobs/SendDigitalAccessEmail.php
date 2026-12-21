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

class SendDigitalAccessEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        Cache::lock('digital-email:'.$this->orderId, 90)->block(5, function () {
            $order = DigitalOrder::findOrFail($this->orderId);
            if ($order->status !== 'paid' || $order->access_email_sent_at || ! filter_var($order->buyer_email, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            $grants = DigitalAccessGrant::where('organization_id', $order->organization_id)
                ->where('digital_order_id', $order->id)->whereNull('revoked_at')->get();
            if ($grants->isEmpty()) {
                return;
            }
            $links = [route('digital-portal.login', ['organization' => $order->organization_id])];
            Mail::send('emails.digital-access', ['order' => $order, 'links' => $links], function ($message) use ($order) {
                $message->to($order->buyer_email)->subject('Acesso aos seus materiais digitais');
            });
            $order->update(['access_email_sent_at' => now()]);
        });
    }
}
