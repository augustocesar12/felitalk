<?php

namespace Tests\Feature;

use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Models\User;
use App\Services\DigitalSales\DigitalCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DigitalPortalLibraryTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create(['name' => 'Empresa '.Str::random(6), 'is_active' => true,
            'settings' => ['feature_entitlements' => ['digital_sales' => true]]]);
    }

    private function product(Organization $org, string $name): DigitalProduct
    {
        return DigitalProduct::create(['organization_id' => $org->id, 'name' => $name,
            'kind' => 'file', 'price_cents' => 2500, 'storage_disk' => 'r2',
            'storage_path' => 'test/book.pdf', 'size_bytes' => 4, 'is_active' => true]);
    }

    public function test_library_tree_search_history_and_viewer_are_buyer_and_tenant_scoped(): void
    {
        $org = $this->organization();
        $foreign = $this->organization();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $foreignUser = User::factory()->create(['organization_id' => $foreign->id, 'role' => User::ROLE_ADMIN]);
        $catalog = app(DigitalCatalogService::class);
        $email = 'cliente@example.test';
        $first = $this->product($org, 'Material Alfa');
        $second = $this->product($org, 'Material Beta');
        $bundle = $catalog->createBundle($org->id, ['name' => 'Combo Estudo', 'price_cents' => 4000], [$first->id, $second->id]);
        $grant = $catalog->grantCourtesy($org->id, $user->id, $bundle->id, $email, 'Cortesia', null, 'Cliente');
        $private = $this->product($org, 'Material de terceiro');
        $otherGrant = $catalog->grantCourtesy($org->id, $user->id, $private->id, 'outro@example.test', 'Cortesia', null);
        $external = $this->product($foreign, 'Material de outra empresa');
        $catalog->grantCourtesy($foreign->id, $foreignUser->id, $external->id, $email, 'Cortesia', null);
        $catalog->createOrder($org->id, $user->id, ['name' => 'Cliente', 'email' => $email], [$first->id]);
        $catalog->createOrder($foreign->id, $foreignUser->id, ['name' => 'Cliente', 'email' => $email], [$external->id]);
        $session = ['digital_portal' => ['organization_id' => $org->id, 'email' => $email,
            'expires_at' => now()->addHour()->timestamp]];
        $url = route('digital-portal.materials');

        $this->withSession($session)->get($url)->assertOk()
            ->assertSee('Combo Estudo')->assertSee('Material Alfa')->assertSee('Material Beta')
            ->assertSee('Histórico de compras')->assertDontSee('Material de terceiro')->assertDontSee('Material de outra empresa');
        $this->get(route('digital-portal.materials', ['q' => 'Beta']))->assertOk()
            ->assertViewHas('links', fn ($links) => $links->count() === 1
                && count($links->first()['children']) === 1 && $links->first()['children'][0]['name'] === 'Material Beta');
        $this->get(route('digital-portal.materials', ['material' => $grant->public_id.':'.$second->id]))
            ->assertOk()->assertViewHas('selected', fn ($selected) => $selected['name'] === 'Material Beta')
            ->assertSee(route('digital-sales.bundle-file', ['grant' => $grant->public_id, 'product' => $second->id]));
        $this->get(route('digital-portal.materials', ['material' => $otherGrant->public_id.':'.$private->id]))
            ->assertOk()->assertViewHas('selected', fn ($selected) => $selected === null)
            ->assertDontSee('Material de terceiro');
        $grant->update(['revoked_at' => now()]);
        $this->get($url)->assertOk()->assertDontSee('Combo Estudo');
    }
}
