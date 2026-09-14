<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('provider', 50)->nullable();
            $table->string('provider_instance_id', 100)->nullable();
            $table->text('value');
            $table->string('normalized_value', 191);
            $table->timestamp('verified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'type', 'normalized_value'], 'contact_identities_lookup_idx');
            $table->index(['organization_id', 'contact_id', 'type'], 'contact_identities_contact_idx');
        });

        Schema::create('external_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type', 80);
            $table->unsignedBigInteger('entity_id');
            $table->string('system', 80);
            $table->string('resource_type', 80);
            $table->string('external_id', 191);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(
                ['organization_id', 'system', 'resource_type', 'external_id'],
                'external_references_source_unique'
            );
            $table->index(['organization_id', 'entity_type', 'entity_id'], 'external_references_entity_idx');
        });

        Schema::create('conversation_contexts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('type', 60)->default('general');
            $table->string('status', 30)->default('active');
            $table->string('source', 30)->default('manual');
            $table->json('metadata')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'conversation_id', 'status'], 'conversation_contexts_active_idx');
        });

        Schema::create('conversation_topics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('context_id')->nullable()->constrained('conversation_contexts')->nullOnDelete();
            $table->string('name', 120);
            $table->string('source', 30)->default('manual');
            $table->decimal('confidence', 5, 4)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'conversation_id', 'ended_at'], 'conversation_topics_active_idx');
        });

        Schema::create('conversation_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_agent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_agent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('from_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('to_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('strategy', 30)->default('manual');
            $table->string('reason')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamps();
            $table->index(['organization_id', 'conversation_id', 'assigned_at'], 'conversation_assignments_history_idx');
        });

        Schema::create('sla_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('priority', 30)->default('normal');
            $table->unsignedInteger('first_response_minutes');
            $table->unsignedInteger('resolution_minutes');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'department_id', 'priority'], 'sla_policies_scope_unique');
        });

        Schema::create('audit_trails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100);
            $table->string('entity_type', 100);
            $table->unsignedBigInteger('entity_id');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('source', 50)->default('application');
            $table->string('correlation_id', 128)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['organization_id', 'entity_type', 'entity_id', 'occurred_at'], 'audit_trails_entity_idx');
            $table->index(['organization_id', 'correlation_id'], 'audit_trails_correlation_idx');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('canonical_status', 30)->nullable()->after('status');
            $table->timestamp('first_response_due_at')->nullable()->after('first_response_at');
            $table->timestamp('resolution_due_at')->nullable()->after('first_response_due_at');
            $table->timestamp('first_responded_at')->nullable()->after('resolution_due_at');
            $table->timestamp('resolved_at')->nullable()->after('first_responded_at');
            $table->timestamp('breached_at')->nullable()->after('resolved_at');
            $table->index(['organization_id', 'canonical_status', 'priority'], 'conversations_canonical_queue_idx');
            $table->index(['organization_id', 'first_response_due_at'], 'conversations_first_response_sla_idx');
            $table->index(['organization_id', 'resolution_due_at'], 'conversations_resolution_sla_idx');
        });

        DB::table('contacts')->whereNotNull('phone')->where('phone', '!=', '')
            ->orderBy('id')->chunkById(500, function ($contacts): void {
                $now = now();
                DB::table('contact_identities')->insertOrIgnore($contacts->map(fn ($contact) => [
                    'organization_id' => $contact->organization_id,
                    'contact_id' => $contact->id,
                    'type' => 'whatsapp',
                    'provider' => null,
                    'provider_instance_id' => null,
                    'value' => $contact->phone,
                    'normalized_value' => preg_replace('/\D+/', '', (string) $contact->phone),
                    'metadata' => json_encode(['backfilled_from' => 'contacts.phone']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        DB::table('conversations')->orderBy('id')->chunkById(500, function ($conversations): void {
            foreach ($conversations as $conversation) {
                DB::table('conversations')->where('id', $conversation->id)->update([
                    'canonical_status' => match ($conversation->status) {
                        'waiting', 'pending_agent', 'transferred' => 'waiting_agent',
                        'open', 'analysis' => 'in_service',
                        'pending_contact' => 'waiting_customer',
                        'paused' => 'waiting_internal',
                        'resolved', 'canceled' => 'resolved',
                        'closed' => 'closed',
                        default => 'new',
                    },
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_canonical_queue_idx');
            $table->dropIndex('conversations_first_response_sla_idx');
            $table->dropIndex('conversations_resolution_sla_idx');
            $table->dropColumn([
                'canonical_status', 'first_response_due_at', 'resolution_due_at',
                'first_responded_at', 'resolved_at', 'breached_at',
            ]);
        });

        Schema::dropIfExists('audit_trails');
        Schema::dropIfExists('sla_policies');
        Schema::dropIfExists('conversation_assignments');
        Schema::dropIfExists('conversation_topics');
        Schema::dropIfExists('conversation_contexts');
        Schema::dropIfExists('external_references');
        Schema::dropIfExists('contact_identities');
    }
};
