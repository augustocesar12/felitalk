<?php

namespace Tests\Feature;

use App\Jobs\NotifyDigitalBuyerPassword;
use App\Jobs\SendDigitalBuyerOtp;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalBuyerAccount;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\DigitalSales\DigitalBuyerLink;
use App\Services\DigitalSales\DigitalBuyerOtp;
use App\Services\DigitalSales\DigitalChatSaleService;
use App\Services\WhatsApp\EvolutionGoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DigitalBuyerIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_sale_activates_once_and_old_sessions_cannot_bypass_password(): void
    {
        Queue::fake();
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true,
            'settings' => ['feature_entitlements' => ['digital_sales' => true]]]);
        config(['digital_sales.buyer_password_organizations' => (string) $org->id, 'event_engine.enabled' => true]);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $department = Department::create(['organization_id' => $org->id, 'name' => 'Atendimento',
            'slug' => 'atendimento', 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $org->id, 'name' => 'Canal',
            'provider' => 'evolution_go', 'instance_key' => 'buyer-test', 'base_url' => 'https://example.test',
            'api_key' => 'test', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Cliente', 'phone' => '5511999999999']);
        $chat = Conversation::create(['organization_id' => $org->id, 'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id, 'current_department_id' => $department->id, 'status' => 'open', 'origin' => 'whatsapp']);
        $product = DigitalProduct::create(['organization_id' => $org->id, 'name' => 'Apostila',
            'price_cents' => 2500, 'storage_disk' => 'r2', 'storage_path' => 'test/book.pdf', 'size_bytes' => 4, 'is_active' => true]);
        $order = app(DigitalChatSaleService::class)->sellConfirmed($user, $chat, [$product->id], 'buyer-activate-key-123', 'Pix',
            ['name' => 'Cliente', 'email' => 'cliente@example.test']);
        $grant = DigitalAccessGrant::where('digital_order_id', $order->id)->firstOrFail();
        $token = parse_url(app(DigitalBuyerLink::class)->issue($grant), PHP_URL_FRAGMENT);
        $password = 'uma frase de senha forte';
        $this->post(route('digital-portal.direct.consume'), ['token' => $token, 'email' => 'cliente@example.test'])
            ->assertRedirect(route('digital-portal.buyer.activate', $org->id));
        $this->get(route('digital-portal.materials'))->assertForbidden();
        $this->post(route('digital-portal.buyer.activate.submit', $org->id), ['password' => $password, 'password_confirmation' => $password])
            ->assertRedirect(route('digital-portal.materials'));
        $account = DigitalBuyerAccount::firstOrFail();
        $this->assertTrue(Hash::driver('argon2id')->check($password, $account->password));
        $this->assertSame($instance->id, (int) $account->whatsapp_instance_id);
        Queue::assertPushed(NotifyDigitalBuyerPassword::class);
        $this->get(route('digital-portal.materials'))->assertOk()->assertSee('Apostila');
        $this->post(route('digital-portal.logout'));
        $this->post(route('digital-portal.direct.consume'), ['token' => $token, 'email' => 'cliente@example.test'])
            ->assertRedirect(route('digital-portal.buyer.password', $org->id));
        $this->withSession(['digital_portal' => ['organization_id' => $org->id, 'email' => $account->email,
            'expires_at' => now()->addHour()->timestamp]])->get(route('digital-portal.materials'))->assertForbidden();
        $this->post(route('digital-portal.buyer.login', $org->id), ['email' => $account->email, 'password' => $password])
            ->assertRedirect(route('digital-portal.materials'));
    }

    public function test_otp_delivery_expiry_retry_and_session_version(): void
    {
        Queue::fake();
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $org->id, 'name' => 'Canal',
            'provider' => 'evolution_go', 'instance_key' => 'otp-test', 'base_url' => 'https://example.test',
            'api_key' => 'test', 'status' => 'connected', 'is_active' => true]);
        $account = DigitalBuyerAccount::create(['organization_id' => $org->id, 'email' => 'cliente@example.test',
            'phone' => '5511999999999', 'whatsapp_instance_id' => $instance->id,
            'password' => Hash::driver('argon2id')->make('uma frase de senha inicial'), 'session_version' => 1]);
        $otp = app(DigitalBuyerOtp::class);
        $this->post(route('digital-portal.buyer.otp', $org->id), ['email' => $account->email])
            ->assertRedirect(route('digital-portal.buyer.reset', $org->id));
        $id = DB::table('digital_buyer_otps')->value('id');
        Queue::assertPushed(SendDigitalBuyerOtp::class);
        $code = null;
        $whatsapp = $this->mock(EvolutionGoService::class);
        $whatsapp->shouldReceive('sendText')->once()->withArgs(function ($channel, $phone, $body) use (&$code, $instance) {
            preg_match('/Código: (\d{6})/', $body, $matches);
            $code = $matches[1] ?? null;

            return $channel->id === $instance->id && $phone === '5511999999999' && $code !== null;
        })->andReturn(['ok' => true]);
        (new SendDigitalBuyerOtp($org->id, $account->id, $id))->handle($otp, $whatsapp);
        $row = DB::table('digital_buyer_otps')->find($id);
        $this->assertSame($otp->digest($id, $code), $row->code_hash);
        $this->assertNotSame($code, $row->code_hash);
        $this->assertNotNull($row->sent_at);
        $this->assertTrue($otp->matchesEcho($instance, ['body' => SendDigitalBuyerOtp::message($code), 'phone' => $account->phone]));
        $this->assertNull($otp->request($account));
        $this->travel(10)->minutes();
        $password = 'uma frase de senha alterada';
        $this->post(route('digital-portal.buyer.reset.submit', $org->id), ['code' => $code, 'password' => $password, 'password_confirmation' => $password])
            ->assertRedirect(route('digital-portal.buyer.password', $org->id));
        $this->assertSame(2, (int) $account->fresh()->session_version);
        $this->assertFalse($otp->reset($account, $code, $password));
        $this->withSession(['digital_portal' => ['organization_id' => $org->id, 'email' => $account->email,
            'buyer_account_id' => $account->id, 'buyer_session_version' => 1,
            'expires_at' => now()->addHour()->timestamp]])->get(route('digital-portal.materials'))->assertForbidden();

        for ($i = 0; $i < 4; $i++) {
            $this->assertNotNull($otp->request($account));
            $this->travel(1)->minutes();
        }
        $this->assertNull($otp->request($account));
        $this->travel(31)->minutes();
        $new = $otp->request($account);
        $this->assertNotNull($new);
        DB::table('digital_buyer_otps')->where('id', $new)->update([
            'code_hash' => $otp->digest($new, '012345'), 'sent_at' => now(), 'expires_at' => now()->addMinutes(15),
        ]);
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($otp->reset($account, '999999', $password));
        }
        $this->assertFalse($otp->reset($account, '012345', $password));
        $this->travel(1)->minutes();
        $fresh = $otp->request($account);
        DB::table('digital_buyer_otps')->where('id', $fresh)->update([
            'code_hash' => $otp->digest($fresh, '012345'), 'sent_at' => now(), 'expires_at' => now()->addMinutes(15),
        ]);
        $this->travel(15)->minutes();
        $this->assertFalse($otp->reset($account, '012345', $password));
    }
}
