<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_tutorial_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tutorial_key', 120);
            $table->string('status', 20)->default('not_started');
            $table->unsignedInteger('current_step_index')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'tutorial_key'], 'user_tutorial_progress_user_tutorial_unique');
            $table->index(['organization_id', 'status'], 'user_tutorial_progress_org_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_tutorial_progress');
    }
};
