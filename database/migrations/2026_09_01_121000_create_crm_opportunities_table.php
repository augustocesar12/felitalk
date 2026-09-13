<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_opportunities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('stage', 40)->default('new');
            $table->unsignedBigInteger('value')->default(0);
            $table->unsignedTinyInteger('probability')->default(10);
            $table->string('source', 60)->nullable();
            $table->timestamp('next_action_at')->nullable();
            $table->string('next_action')->nullable();
            $table->text('notes')->nullable();
            $table->string('lost_reason')->nullable();
            $table->timestamp('won_at')->nullable();
            $table->timestamp('lost_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'stage', 'next_action_at'], 'crm_opportunities_pipeline_idx');
            $table->index(['organization_id', 'assigned_user_id', 'stage'], 'crm_opportunities_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_opportunities');
    }
};
