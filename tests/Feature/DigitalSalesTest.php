<?php

namespace Tests\Feature;

use App\Jobs\PrepareDigitalPdf;
use App\Jobs\SendDigitalAccessEmail;
use App\Jobs\SendDigitalChatAccess;
use App\Jobs\SendDigitalPortalLogin;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\DigitalSales\DigitalAutomationSettings;
use App\Services\DigitalSales\DigitalCatalogService;
use App\Services\DigitalSales\DigitalChatSaleService;
use App\Services\DigitalSales\DigitalPdfWatermark;
use App\Services\DigitalSales\DigitalPortalAccess;
use App\Services\Mail\InstanceMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DigitalSalesTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create(['name' => 'Empresa '.Str::random(6), 'is_active' => true,
            'settings' => ['feature_entitlements' => ['digital_sales' => true]]]);
    }

    private function product(Organization $organization): DigitalProduct
    {
        return DigitalProduct::create(['organization_id' => $organization->id, 'name' => 'Apostila',
            'price_cents' => 2500, 'storage_disk' => 'r2', 'storage_path' => 'test/book.pdf',
            'size_bytes' => 4, 'is_active' => true]);
    }

    private function pdf(): string
    {
        return base64_decode('JVBERi0xLjMKJeLjz9MKMSAwIG9iago8PAovUHJvZHVjZXIgKHB5cGRmKQo+PgplbmRvYmoKMiAwIG9iago8PAovVHlwZSAvUGFnZXMKL0NvdW50IDEKL0tpZHMgWyA0IDAgUiBdCj4+CmVuZG9iagozIDAgb2JqCjw8Ci9UeXBlIC9DYXRhbG9nCi9QYWdlcyAyIDAgUgo+PgplbmRvYmoKNCAwIG9iago8PAovVHlwZSAvUGFnZQovUmVzb3VyY2VzIDw8Cj4+Ci9NZWRpYUJveCBbIDAuMCAwLjAgNTk1IDg0MiBdCi9QYXJlbnQgMiAwIFIKPj4KZW5kb2JqCnhyZWYKMCA1CjAwMDAwMDAwMDAgNjU1MzUgZiAKMDAwMDAwMDAxNSAwMDAwMCBuIAowMDAwMDAwMDU0IDAwMDAwIG4gCjAwMDAwMDAxMTMgMDAwMDAgbiAKMDAwMDAwMDE2MiAwMDAwMCBuIAp0cmFpbGVyCjw8Ci9TaXplIDUKL1Jvb3QgMyAwIFIKL0luZm8gMSAwIFIKPj4Kc3RhcnR4cmVmCjI1NgolJUVPRgo=');
    }

    private function portalSession(Organization $org, string $email): array
    {
        return ['digital_portal' => ['organization_id' => $org->id, 'email' => $email,
            'expires_at' => now()->addHour()->timestamp]];
    }

    public function test_automation_is_opt_in_per_organization(): void
    {
        $org = $this->organization();
        $other = $this->organization();
        $settings = app(DigitalAutomationSettings::class);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);

        $this->assertFalse($settings->enabled($org));
        $settings->update($org->id, $user->id, true);
        $this->assertTrue($settings->enabled($org->fresh()));
        $this->assertFalse($settings->enabled($other->fresh()));
        $settings->update($org->id, $user->id, false);
        $this->assertFalse($settings->enabled($org->fresh()));
    }

    public function test_chat_order_can_be_created_without_email_and_has_no_access_before_payment(): void
    {
        $org = $this->organization();
        $product = $this->product($org);
        $order = app(DigitalCatalogService::class)->createOrder($org->id, null,
            ['name' => 'Contato', 'phone' => '5511999999999'], [$product->id]);

        $this->assertNull($order->buyer_email);
        $this->assertSame('pending', $order->status);
        $this->assertDatabaseCount('digital_access_grants', 0);
    }

    public function test_admin_can_confirm_legacy_buyer_name_and_email(): void
    {
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Apelido WhatsApp', 'phone' => '5511999999999']);
        $order = app(DigitalCatalogService::class)->createOrder($org->id, $user->id,
            ['name' => $contact->name, 'phone' => $contact->phone], [$this->product($org)->id]);
        $this->actingAs($user)->post(route('digital-sales.orders.bind-email', $order->id), [
            'buyer_name' => 'Nome confirmado',
            'buyer_email' => 'cliente@example.test',
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Nome confirmado', $order->fresh()->buyer_name);
        $this->assertSame('cliente@example.test', $order->fresh()->buyer_email);
        $this->assertSame('Apelido WhatsApp', $contact->fresh()->name);
    }

    public function test_chat_confirmation_creates_access_and_queues_one_message(): void
    {
        Queue::fake();
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $department = Department::create(['organization_id' => $org->id, 'name' => 'Atendimento',
            'slug' => 'atendimento', 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $org->id, 'name' => 'Canal',
            'provider' => 'evolution_go', 'instance_key' => 'digital-test', 'base_url' => 'https://example.test',
            'api_key' => 'test', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Cliente',
            'phone' => '5511999999999']);
        $chat = Conversation::create(['organization_id' => $org->id,
            'whatsapp_instance_id' => $instance->id, 'contact_id' => $contact->id,
            'current_department_id' => $department->id, 'status' => 'open', 'origin' => 'whatsapp']);
        $product = $this->product($org);
        $sales = app(DigitalChatSaleService::class);
        $order = $sales->create($user, $chat, [$product->id], 'test-request-key-123');
        $this->assertNull($order->buyer_email);
        $this->assertDatabaseCount('digital_access_grants', 0);

        try {
            $sales->confirm($user, $chat, $order->id, 'Pix conferido');
            $this->fail('Pagamento sem e-mail liberou acesso.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('digital_access_grants', 0);
        $order->update(['buyer_email' => 'cliente@example.test']);
        $paid = $sales->confirm($user, $chat, $order->id, 'Pix conferido');
        $again = $sales->confirm($user, $chat, $order->id, 'Pix conferido');
        $this->assertSame('paid', $paid->status);
        $this->assertSame($paid->access_message_id, $again->access_message_id);
        $this->assertDatabaseCount('digital_access_grants', 1);
        $this->assertDatabaseHas('digital_orders', ['id' => $order->id, 'payment_confirmed_by' => $user->id]);
        Queue::assertPushed(SendDigitalChatAccess::class, 1);
        $message = DB::table('conversation_messages')->where('id', $paid->access_message_id)->value('body');
        $this->assertStringContainsString(route('digital-portal.direct').'#', $message);
        $this->assertDatabaseCount('digital_buyer_links', 1);
    }

    public function test_upload_reserves_quota_and_stores_private_tenant_key(): void
    {
        Storage::fake('r2');
        config(['digital_sales.disk' => 'r2', 'storage_quota.enabled' => false]);
        $org = $this->organization();
        $product = app(DigitalCatalogService::class)->createProduct($org->id,
            ['name' => 'Apostila', 'price_cents' => 2500], UploadedFile::fake()->create('book.pdf', 1, 'application/pdf'));
        Storage::disk('r2')->assertExists($product->storage_path);
        $this->assertStringContainsString('/digital-products/', $product->storage_path);
        $this->assertDatabaseHas('organization_storage_usages', ['organization_id' => $org->id, 'used_bytes' => 1024]);
    }

    public function test_manual_order_cannot_include_another_tenants_product(): void
    {
        $org = $this->organization();
        $foreign = $this->product($this->organization());
        $this->expectException(RuntimeException::class);
        app(DigitalCatalogService::class)->createOrder($org->id, null,
            ['name' => 'Cliente', 'email' => 'cliente@example.test'], [$foreign->id]);
    }

    public function test_courtesy_has_no_payment_and_revoked_links_do_not_work(): void
    {
        Storage::fake('r2');
        Storage::disk('r2')->put('test/book.pdf', $this->pdf());
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $product = $this->product($org);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $product->id,
            'Cliente@example.test', 'Cortesia comercial', null);
        $this->assertDatabaseCount('digital_orders', 0);
        $url = URL::temporarySignedRoute('digital-sales.download', now()->addMinutes(10), ['grant' => $grant->public_id]);
        $this->get($url)->assertRedirect(route('digital-portal.login', ['organization' => $org->id]));
        $this->withSession($this->portalSession($org, 'outro@example.test'))->get($url)->assertNotFound();
        $this->withSession($this->portalSession($this->organization(), 'cliente@example.test'))->get($url)->assertNotFound();
        $response = $this->withSession($this->portalSession($org, 'cliente@example.test'))->get($url)->assertOk();
        $body = $response->streamedContent();
        $this->assertNotSame($this->pdf(), $body);
        $response->assertHeader('Accept-Ranges', 'bytes')->assertHeader('Content-Length', (string) strlen($body));
        $partial = $this->get($url, ['Range' => 'bytes=0-31'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-31/'.strlen($body))
            ->assertHeader('Content-Length', '32');
        $this->assertSame(substr($body, 0, 32), $partial->streamedContent());
        $suffix = $this->get($url, ['Range' => 'bytes=-16'])->assertStatus(206);
        $this->assertSame(substr($body, -16), $suffix->streamedContent());
        $this->get($url, ['Range' => 'bytes='.strlen($body).'-'])->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */'.strlen($body));
        $this->withSession($this->portalSession($org, 'outro@example.test'))
            ->get($url, ['Range' => 'bytes=0-31'])->assertNotFound();
        $this->withSession($this->portalSession($org, 'cliente@example.test'));
        Storage::disk('r2')->assertExists('test/book.pdf');
        $this->assertSame($this->pdf(), Storage::disk('r2')->get('test/book.pdf'));
        $grant->update(['revoked_at' => now()]);
        $this->get($url)->assertStatus(410);
    }

    public function test_async_pdf_requires_authorized_session_and_queues_without_running_in_web(): void
    {
        Storage::fake('r2');
        Queue::fake();
        config(['digital_sales.watermark_async' => true, 'queue.default' => 'database']);
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $product = $this->product($org);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $product->id,
            'cliente@example.test', 'Cortesia', null, 'Cliente');
        $url = route('digital-sales.download', ['grant' => $grant->public_id]);

        $this->withSession($this->portalSession($org, 'outro@example.test'))->get($url)->assertNotFound();
        Queue::assertNothingPushed();
        $this->withSession($this->portalSession($org, 'cliente@example.test'))->get($url)
            ->assertStatus(202)->assertSee('Estamos preparando seu material');
        Queue::assertPushed(PrepareDigitalPdf::class, fn ($job) => $job->organizationId === $org->id && $job->grantId === $grant->id
            && $job->productId === $product->id && $job->queue === 'digital-pdf');
        $grant->update(['revoked_at' => now()]);
        $this->get($url)->assertStatus(410);
    }

    public function test_pdf_failure_pauses_requeue_and_shows_friendly_error(): void
    {
        Storage::fake('r2');
        Queue::fake();
        config(['digital_sales.watermark_async' => true, 'queue.default' => 'database', 'cache.default' => 'array']);
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $product = $this->product($org);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $product->id,
            'cliente@example.test', 'Cortesia', null, 'Cliente');
        $job = new PrepareDigitalPdf($org->id, $grant->id, $product->id);
        $job->failed(new RuntimeException('error without sensitive details'));
        $url = route('digital-sales.download', ['grant' => $grant->public_id]);

        $this->withSession($this->portalSession($org, 'cliente@example.test'))->get($url)
            ->assertStatus(503)->assertSee('Não foi possível preparar seu material')->assertHeader('Retry-After', '600');
        Queue::assertNothingPushed();
        $this->withSession($this->portalSession($org, 'outro@example.test'))->get($url)->assertNotFound();
    }

    public function test_pdf_job_revalidates_revocation_before_preparing(): void
    {
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $product = $this->product($org);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $product->id,
            'cliente@example.test', 'Cortesia', null, 'Cliente');
        $grant->update(['revoked_at' => now()]);
        $pdf = Mockery::mock(DigitalPdfWatermark::class);
        $pdf->shouldNotReceive('prepare');
        (new PrepareDigitalPdf($org->id, $grant->id, $product->id))
            ->handle($pdf, app(DigitalPortalAccess::class));
    }

    public function test_portal_token_single_use_and_session_required_for_permanent_link(): void
    {
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $this->product($org)->id,
            'cliente@example.test', 'Cortesia', null, 'Cliente');
        $token = Str::random(64);
        DB::table('digital_portal_tokens')->insert([
            'organization_id' => $org->id, 'buyer_email' => 'cliente@example.test',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(15),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post(route('digital-portal.consume', $token))->assertRedirect(route('digital-portal.materials'));
        $this->get(route('digital-portal.materials'))->assertOk()->assertSee(route('digital-sales.download', $grant->public_id));
        $this->post(route('digital-portal.consume', $token))->assertStatus(410);
        $this->withSession(['digital_portal' => ['organization_id' => $org->id,
            'email' => 'cliente@example.test', 'expires_at' => now()->subMinute()->timestamp]])
            ->get(route('digital-sales.download', $grant->public_id))
            ->assertRedirect(route('digital-portal.login', ['organization' => $org->id]));
    }

    public function test_admin_cannot_revoke_foreign_grants_and_disabled_feature_is_denied(): void
    {
        $org = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $other = $this->organization();
        $product = $this->product($other);
        $grant = DigitalAccessGrant::create(['public_id' => (string) Str::uuid(), 'organization_id' => $other->id,
            'digital_product_id' => $product->id, 'buyer_email' => 'a@example.test', 'source' => 'courtesy']);
        $this->actingAs($user)->post(route('digital-sales.grants.revoke', $grant->id))->assertNotFound();
        $org->update(['settings' => ['feature_entitlements' => ['digital_sales' => false]]]);
        $this->actingAs($user)->get(route('digital-sales.index'))->assertForbidden();
    }

    public function test_asaas_webhook_checks_secret_and_grants_once_then_revokes_on_refund(): void
    {
        Queue::fake();
        $org = $this->organization();
        $product = $this->product($org);
        $order = app(DigitalCatalogService::class)->createOrder($org->id, null,
            ['name' => 'Cliente', 'email' => 'cliente@example.test'], [$product->id]);
        $department = Department::create(['organization_id' => $org->id, 'name' => 'Financeiro', 'slug' => 'financeiro',
            'payment_enabled' => true, 'payment_provider' => 'asaas',
            'payment_settings' => ['environment' => 'sandbox', 'last_test_status' => 'success', 'validated_at' => now()->toISOString()],
            'payment_credentials' => ['api_key' => 'test-key', 'webhook_secret' => str_repeat('s', 40)]]);
        $order->update(['payment_department_id' => $department->id, 'payment_provider' => 'asaas', 'provider_payment_id' => 'pay_test']);
        $reference = 'digital-'.$order->public_id;
        Http::fake(['*/payments/pay_test' => Http::sequence()
            ->push(['id' => 'pay_test', 'externalReference' => $reference, 'value' => 25, 'status' => 'CONFIRMED'])
            ->push(['id' => 'pay_test', 'externalReference' => $reference, 'value' => 25, 'status' => 'RECEIVED'])
            ->push(['id' => 'pay_test', 'externalReference' => $reference, 'value' => 25, 'status' => 'REFUNDED'])]);
        $payload = ['payment' => ['id' => 'pay_test', 'externalReference' => $reference]];
        $this->postJson('/webhooks/asaas', $payload, ['asaas-access-token' => 'wrong'])->assertForbidden();
        $this->postJson('/webhooks/asaas', $payload, ['asaas-access-token' => str_repeat('s', 40)])->assertOk();
        $this->postJson('/webhooks/asaas', $payload, ['asaas-access-token' => str_repeat('s', 40)])->assertOk();
        $this->assertDatabaseCount('digital_access_grants', 1);
        Queue::assertPushed(SendDigitalAccessEmail::class, 1);
        $this->postJson('/webhooks/asaas', $payload, ['asaas-access-token' => str_repeat('s', 40)])->assertOk();
        $this->assertSame('reversed', $order->fresh()->status);
        $this->assertNotNull(DigitalAccessGrant::firstOrFail()->revoked_at);
    }

    public function test_digital_mail_uses_existing_brevo_api_even_with_log_mailer(): void
    {
        config([
            'mail.default' => 'log',
            'services.brevo.api_key' => 'test-key',
            'services.brevo.api_url' => 'https://brevo.example.test/email',
            'services.brevo.from_address' => 'noreply@example.test',
            'services.brevo.from_name' => 'FeliTalk',
        ]);
        Http::fake(['https://brevo.example.test/email' => Http::response(['messageId' => 'test-message'], 201)]);
        $org = $this->organization();
        $product = $this->product($org);
        $order = app(DigitalCatalogService::class)->createOrder($org->id, null,
            ['name' => 'Comprador confirmado', 'email' => 'cliente@example.test'], [$product->id]);
        $order->update(['status' => 'paid', 'paid_at' => now()]);
        DigitalAccessGrant::create([
            'public_id' => (string) Str::uuid(), 'organization_id' => $org->id,
            'digital_order_id' => $order->id, 'digital_product_id' => $product->id,
            'buyer_email' => $order->buyer_email, 'source' => 'purchase',
        ]);

        $mail = app(InstanceMailService::class);
        (new SendDigitalAccessEmail($order->id))->handle($mail);
        $this->assertNotNull($order->fresh()->access_email_sent_at);
        (new SendDigitalAccessEmail($order->id))->handle($mail);
        (new SendDigitalPortalLogin($org->id, $order->buyer_email))->handle($mail);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['to'][0]['email'] === $order->buyer_email
            && str_contains($request['htmlContent'], route('digital-portal.login', ['organization' => $org->id])));
        Http::assertSent(fn ($request) => $request['to'][0]['email'] === $order->buyer_email
            && str_contains($request['htmlContent'], '/digital-portal/acesso/'));
        $this->assertDatabaseCount('digital_portal_tokens', 1);
    }

    public function test_digital_mail_without_real_transport_does_not_mark_as_sent_or_leave_login_token(): void
    {
        config(['mail.default' => 'log', 'services.brevo.api_key' => null]);
        Http::fake();
        $org = $this->organization();
        $product = $this->product($org);
        $order = app(DigitalCatalogService::class)->createOrder($org->id, null,
            ['name' => 'Cliente', 'email' => 'cliente@example.test'], [$product->id]);
        $order->update(['status' => 'paid', 'paid_at' => now()]);
        DigitalAccessGrant::create([
            'public_id' => (string) Str::uuid(), 'organization_id' => $org->id,
            'digital_order_id' => $order->id, 'digital_product_id' => $product->id,
            'buyer_email' => $order->buyer_email, 'source' => 'purchase',
        ]);

        $mail = app(InstanceMailService::class);
        foreach ([new SendDigitalAccessEmail($order->id), new SendDigitalPortalLogin($org->id, $order->buyer_email)] as $job) {
            try {
                $job->handle($mail);
                $this->fail('O mailer de log foi aceito como envio real.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Configure o Brevo', $exception->getMessage());
            }
        }

        $this->assertNull($order->fresh()->access_email_sent_at);
        $this->assertDatabaseCount('digital_portal_tokens', 0);
        Http::assertNothingSent();
    }

    public function test_bundle_sells_at_its_own_price_and_grants_only_its_files(): void
    {
        Storage::fake('r2');
        $org = $this->organization();
        $first = $this->product($org);
        $second = DigitalProduct::create(['organization_id' => $org->id, 'kind' => 'file',
            'name' => 'Segundo PDF', 'price_cents' => 1800, 'storage_disk' => 'r2',
            'storage_path' => 'test/second.pdf', 'size_bytes' => 4, 'is_active' => true]);
        $other = $this->product($this->organization());
        Storage::disk('r2')->put('test/book.pdf', $this->pdf());
        Storage::disk('r2')->put('test/second.pdf', $this->pdf());
        $catalog = app(DigitalCatalogService::class);
        $bundle = $catalog->createBundle($org->id, ['name' => 'Combo', 'price_cents' => 3000],
            [$first->id, $second->id]);
        $order = $catalog->createOrder($org->id, null,
            ['name' => 'Cliente', 'email' => 'cliente@example.test'], [$bundle->id]);
        $this->assertSame(3000, $order->total_cents);
        $this->assertCount(1, $order->items);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $grant = $catalog->grantCourtesy($org->id, $user->id, $bundle->id, 'a@example.test', 'Teste', null);
        $expires = now()->addMinutes(10);
        $url = URL::temporarySignedRoute('digital-sales.download', $expires, ['grant' => $grant->public_id]);
        $this->withSession($this->portalSession($org, 'a@example.test'))->get($url)->assertOk()->assertSee('Segundo PDF');
        $fileUrl = URL::temporarySignedRoute('digital-sales.bundle-file', $expires,
            ['grant' => $grant->public_id, 'product' => $second->id]);
        $this->get($fileUrl)->assertOk()->streamedContent();
        $foreignUrl = URL::temporarySignedRoute('digital-sales.bundle-file', $expires,
            ['grant' => $grant->public_id, 'product' => $other->id]);
        $this->get($foreignUrl)->assertNotFound();
        $grant->update(['revoked_at' => now()]);
        $this->get($fileUrl)->assertStatus(410);
    }

    public function test_bundle_components_are_tenant_scoped_and_frozen_after_use(): void
    {
        $org = $this->organization();
        $first = $this->product($org);
        $second = $this->product($org);
        $foreign = $this->product($this->organization());
        $catalog = app(DigitalCatalogService::class);
        try {
            $catalog->createBundle($org->id, ['name' => 'Inválido', 'price_cents' => 100],
                [$first->id, $foreign->id]);
            $this->fail('Um arquivo de outra empresa foi aceito.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('components', $e->errors());
        }
        $bundle = $catalog->createBundle($org->id, ['name' => 'Combo', 'price_cents' => 3000],
            [$first->id, $second->id]);
        $catalog->createOrder($org->id, null, ['name' => 'Cliente'], [$bundle->id]);
        $third = $this->product($org);
        $this->expectException(ValidationException::class);
        $catalog->updateProduct($org->id, $bundle->id, ['name' => 'Combo'], [$first->id, $third->id]);
    }
}
