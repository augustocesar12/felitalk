<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_buyer_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('digital_access_grant_id')->constrained('digital_access_grants')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'digital_access_grant_id'], 'digital_buyer_links_org_grant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_buyer_links');
    }
};
