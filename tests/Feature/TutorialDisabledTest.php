<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\Tutorial\TutorialProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TutorialDisabledTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_switch_hides_tutorials_and_rejects_progress_updates(): void
    {
        config()->set('tutorials.enabled', false);
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->assertNull(
            app(TutorialProgressService::class)->currentPayload($user, 'conversations.index')
        );

        $this->actingAs($user)
            ->postJson(route('tutorials.progress.update', 'platform-overview'), [
                'action' => 'start',
                'step_index' => 0,
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('user_tutorial_progress', 0);
    }
}
