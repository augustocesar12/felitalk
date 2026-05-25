<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'show_attendant_name_on_messages')) {
                $table->boolean('show_attendant_name_on_messages')
                    ->nullable()
                    ->after('is_active');
            }
        });

        Schema::table('departments', function (Blueprint $table) {
            if (! Schema::hasColumn('departments', 'show_attendant_name_on_messages')) {
                $table->boolean('show_attendant_name_on_messages')
                    ->default(true)
                    ->after('is_ticket_department');
            }
        });

        DB::table('departments')
            ->whereNull('show_attendant_name_on_messages')
            ->update(['show_attendant_name_on_messages' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'show_attendant_name_on_messages')) {
                $table->dropColumn('show_attendant_name_on_messages');
            }
        });

        Schema::table('departments', function (Blueprint $table) {
            if (Schema::hasColumn('departments', 'show_attendant_name_on_messages')) {
                $table->dropColumn('show_attendant_name_on_messages');
            }
        });
    }
};
