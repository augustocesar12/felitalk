<?php

namespace Tests\Unit;

use App\Services\Automation\AutomationTemplateCatalog;
use Tests\TestCase;

final class AutomationTemplateCatalogTest extends TestCase
{
    public function test_catalog_is_metadata_only_and_reuses_scheduling_across_niches(): void
    {
        $catalog = app(AutomationTemplateCatalog::class);
        $profiles = $catalog->profiles();
        $this->assertCount(3, $profiles);
        $this->assertSame('digital_sales', $catalog->profiles('apostilas_digitais')[0]['slug']);
        $this->assertSame($catalog->profiles('barbearia'), $catalog->profiles('manicure'));
        $this->assertSame($catalog->profiles('barbearia'), $catalog->profiles('salao'));
        $this->assertSame('department_triage', $catalog->profiles('contabilidade')[0]['slug']);
        $this->assertNotContains('scheduling.enabled', $catalog->profiles('contabilidade')[0]['required_entitlements']);
        $this->assertSame([], $catalog->profiles('unknown'));
        foreach ($profiles as $profile) {
            $this->assertSame('draft', $profile['status']);
            $this->assertArrayNotHasKey('artifact', $profile);
            $this->assertArrayNotHasKey('credentials', $profile);
        }
    }
}
