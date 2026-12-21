<?php

namespace App\Jobs;

use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Services\Mail\InstanceMailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class SendDigitalAccessEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $orderId) {}

    public function handle(InstanceMailService $mail): void
    {
        Cache::lock('digital-email:'.$this->orderId, 90)->block(5, function () use ($mail) {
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
            $mail->sendDigitalRecipient(
                (int) $order->organization_id, $order->buyer_email, $order->buyer_name,
                'Acesso aos seus materiais digitais', view('emails.digital-access', ['order' => $order, 'links' => $links])->render(),
            );
            $order->update(['access_email_sent_at' => now()]);
        });
    }
}
