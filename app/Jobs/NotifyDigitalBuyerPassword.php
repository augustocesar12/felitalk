<?php

namespace App\Jobs;

use App\Models\DigitalBuyerAccount;
use App\Services\Mail\InstanceMailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class NotifyDigitalBuyerPassword implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $organizationId, public int $accountId, public bool $reset = false) {}

    public function handle(InstanceMailService $mail): void
    {
        $account = DigitalBuyerAccount::where('organization_id', $this->organizationId)->find($this->accountId);
        if (! $account) {
            return;
        }
        $subject = $this->reset ? 'Sua senha foi redefinida' : 'Sua conta de materiais foi ativada';
        $mail->sendDigitalRecipient($this->organizationId, $account->email, $account->email, $subject,
            '<p>'.$subject.'. Caso não reconheça esta ação, fale com a empresa vendedora.</p><p><a href="'.e(route('digital-portal.login', $this->organizationId)).'">Meus materiais</a></p>');
    }
}
