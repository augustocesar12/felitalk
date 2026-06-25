<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('department_payment_products')) {
            $this->ensureIndexes();

            return;
        }

        Schema::create('department_payment_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('amount');
            $table->boolean('requires_student_context')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'department_id', 'is_active'], 'dpp_org_dep_active_idx');
            $table->index(['department_id', 'sort_order'], 'dpp_dep_sort_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('department_payment_products');
    }

    private function ensureIndexes(): void
    {
        $indexes = collect(DB::select('SHOW INDEX FROM department_payment_products'))
            ->pluck('Key_name')
            ->filter()
            ->unique()
            ->values()
            ->all();

        Schema::table('department_payment_products', function (Blueprint $table) use ($indexes) {
            if (! in_array('dpp_org_dep_active_idx', $indexes, true)) {
                $table->index(['organization_id', 'department_id', 'is_active'], 'dpp_org_dep_active_idx');
            }

            if (! in_array('dpp_dep_sort_idx', $indexes, true)) {
                $table->index(['department_id', 'sort_order'], 'dpp_dep_sort_idx');
            }
        });
    }
};
