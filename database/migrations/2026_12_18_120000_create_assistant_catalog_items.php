<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('assistant_catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_workspace_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('name_key', 100);
            $table->json('aliases')->nullable();
            $table->unsignedBigInteger('unit_price_cents')->nullable();
            $table->date('effective_from')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'assistant_workspace_id', 'name_key'], 'assistant_catalog_scope_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_catalog_items');
    }
};
