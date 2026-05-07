<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('departments', 'is_public_entry')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->boolean('is_public_entry')->default(true)->after('is_active');
                $table->index(['organization_id', 'is_public_entry'], 'departments_org_public_entry_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('departments', 'is_public_entry')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->dropIndex('departments_org_public_entry_idx');
                $table->dropColumn('is_public_entry');
            });
        }
    }
};
