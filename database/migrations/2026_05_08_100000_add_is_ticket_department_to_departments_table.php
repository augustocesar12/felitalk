<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            if (! Schema::hasColumn('departments', 'is_ticket_department')) {
                $table->boolean('is_ticket_department')
                    ->default(false)
                    ->after('is_internal_entry');
            }
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            if (Schema::hasColumn('departments', 'is_ticket_department')) {
                $table->dropColumn('is_ticket_department');
            }
        });
    }
};
