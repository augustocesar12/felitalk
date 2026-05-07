<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            if (! Schema::hasColumn('contacts', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('contact_type');
                $table->index(['organization_id', 'is_active']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            if (Schema::hasColumn('contacts', 'is_active')) {
                $table->dropIndex('contacts_organization_id_is_active_index');
                $table->dropColumn('is_active');
            }
        });
    }
};
