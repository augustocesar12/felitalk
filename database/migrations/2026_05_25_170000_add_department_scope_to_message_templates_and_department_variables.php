<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->text('custom_message_variables')->nullable()->after('show_attendant_name_on_messages');
        });

        Schema::table('message_templates', function (Blueprint $table) {
            $table->foreignId('department_id')
                ->nullable()
                ->after('organization_id')
                ->constrained('departments')
                ->nullOnDelete();

            $table->index(['organization_id', 'department_id', 'channel', 'is_active'], 'message_templates_department_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->dropIndex('message_templates_department_scope_idx');
            $table->dropConstrainedForeignId('department_id');
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn('custom_message_variables');
        });
    }
};
