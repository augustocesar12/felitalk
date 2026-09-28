<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_company_contact', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->string('role', 100)->nullable();
            $table->string('position', 150)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['customer_company_id', 'contact_id'], 'customer_company_contact_unique');
            $table->index(['organization_id', 'contact_id']);
            $table->index(['organization_id', 'customer_company_id', 'is_primary'], 'customer_company_primary_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_company_contact');
    }
};
