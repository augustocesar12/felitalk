<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductionV1DomainSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_v1_domain_tables_are_additive_and_tenant_aware(): void
    {
        foreach ([
            'pipelines',
            'pipeline_stages',
            'opportunities',
            'opportunity_activities',
            'automation_rules',
            'rule_executions',
            'video_rooms',
            'video_participants',
            'video_sessions',
            'video_invites',
        ] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'organization_id'), "{$table} must be tenant-aware.");
        }

        $this->assertTrue(Schema::hasColumns('opportunities', [
            'pipeline_id', 'pipeline_stage_id', 'contact_id', 'conversation_id', 'owner_id', 'department_id',
        ]));
        $this->assertTrue(Schema::hasColumns('automation_rules', [
            'trigger', 'conditions', 'actions', 'priority', 'enabled', 'stop_processing',
        ]));
        $this->assertTrue(Schema::hasColumns('video_rooms', [
            'public_id', 'provider', 'provider_room_name', 'conversation_id', 'contact_id', 'opportunity_id', 'expires_at',
        ]));
        $this->assertTrue(Schema::hasColumns('video_invites', [
            'public_id', 'token_hash', 'expires_at', 'accepted_at', 'revoked_at',
        ]));
    }
}
