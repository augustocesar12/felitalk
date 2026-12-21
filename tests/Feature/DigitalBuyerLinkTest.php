<?php

namespace Tests\Feature;

use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Models\User;
use App\Services\DigitalSales\DigitalBuyerLink;
use App\Services\DigitalSales\DigitalCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DigitalBuyerLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_individual_link_authenticates_correct_email_and_revocation_blocks_session(): void
    {
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true]);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $product = DigitalProduct::create(['organization_id' => $org->id, 'kind' => 'file',
            'name' => 'Material', 'price_cents' => 100, 'storage_disk' => 'r2',
            'storage_path' => 'private/test.pdf', 'size_bytes' => 10, 'is_active' => true]);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $product->id,
            'cliente@example.test', 'Teste', null, 'Cliente');
        $url = app(DigitalBuyerLink::class)->issue($grant);
        $token = parse_url($url, PHP_URL_FRAGMENT);
        $this->assertNotEmpty($token);
        $this->assertDatabaseHas('digital_buyer_links', ['token_hash' => hash('sha256', $token)]);

        $this->post(route('digital-portal.direct.consume'), ['token' => $token, 'email' => 'outro@example.test'])
            ->assertForbidden()->assertSee('Não foi possível validar o acesso');
        $this->post(route('digital-portal.direct.consume'), ['token' => $token, 'email' => 'Cliente@example.test'])
            ->assertRedirect(route('digital-portal.materials'));
        $this->get(route('digital-portal.materials'))->assertOk()->assertSee('Material');

        DB::table('digital_buyer_links')->where('token_hash', hash('sha256', $token))->update(['revoked_at' => now()]);
        $this->get(route('digital-portal.materials'))->assertForbidden();
    }

    public function test_revocation_invalidates_links_without_revoking_purchase(): void
    {
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true]);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $product = DigitalProduct::create(['organization_id' => $org->id, 'kind' => 'file',
            'name' => 'Material', 'price_cents' => 100, 'storage_disk' => 'r2',
            'storage_path' => 'private/test.pdf', 'size_bytes' => 10, 'is_active' => true]);
        $grant = app(DigitalCatalogService::class)->grantCourtesy($org->id, $user->id, $product->id,
            'cliente@example.test', 'Teste', null, 'Cliente');
        $service = app(DigitalBuyerLink::class);
        $token = parse_url($service->issue($grant), PHP_URL_FRAGMENT);
        $this->post(route('digital-portal.direct.consume'), ['token' => $token, 'email' => 'cliente@example.test'])
            ->assertRedirect(route('digital-portal.materials'));
        $this->assertSame(1, $service->revokeForGrant($grant));
        $this->assertNull($grant->fresh()->revoked_at);
        $this->get(route('digital-portal.materials'))->assertForbidden();
        $replacement = parse_url($service->issue($grant->fresh()), PHP_URL_FRAGMENT);
        $this->post(route('digital-portal.direct.consume'), ['token' => $replacement, 'email' => 'cliente@example.test'])
            ->assertRedirect(route('digital-portal.materials'));
    }
}
