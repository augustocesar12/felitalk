<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('legal_name');
            $table->string('trade_name')->nullable();
            $table->string('tax_id_type', 32)->nullable();
            $table->string('tax_id', 80)->nullable();
            $table->string('tax_id_normalized', 80)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('website')->nullable();
            $table->string('status', 32)->default('active');
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->json('custom_data')->nullable();
            $table->timestamps();

            $table->unique(
                ['organization_id', 'tax_id_type', 'tax_id_normalized'],
                'customer_companies_org_tax_unique'
            );
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'legal_name']);
            $table->index(['organization_id', 'trade_name']);
            $table->index(['organization_id', 'department_id']);
            $table->index(['organization_id', 'responsible_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_companies');
    }
};
