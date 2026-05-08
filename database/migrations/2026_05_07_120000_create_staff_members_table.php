<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('staff_type', 50)->default('employee');
            $table->string('registration_code', 100)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->string('document', 50)->nullable();
            $table->string('department_name')->nullable();
            $table->string('job_title')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'registration_code'], 'staff_org_registration_unique');
            $table->index(['organization_id', 'phone'], 'staff_org_phone_index');
            $table->index(['organization_id', 'staff_type'], 'staff_org_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_members');
    }
};
