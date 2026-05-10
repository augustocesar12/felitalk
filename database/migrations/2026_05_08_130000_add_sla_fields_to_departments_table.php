<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            if (! Schema::hasColumn('departments', 'sla_department_first_response_minutes')) {
                $table->unsignedInteger('sla_department_first_response_minutes')->nullable()->after('is_ticket_department');
            }
            if (! Schema::hasColumn('departments', 'sla_attendant_first_response_minutes')) {
                $table->unsignedInteger('sla_attendant_first_response_minutes')->nullable()->after('sla_department_first_response_minutes');
            }
            if (! Schema::hasColumn('departments', 'sla_notify_responsible_after_minutes')) {
                $table->unsignedInteger('sla_notify_responsible_after_minutes')->nullable()->after('sla_attendant_first_response_minutes');
            }
            if (! Schema::hasColumn('departments', 'sla_notify_attendant_after_minutes')) {
                $table->unsignedInteger('sla_notify_attendant_after_minutes')->nullable()->after('sla_notify_responsible_after_minutes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            foreach ([
                'sla_department_first_response_minutes',
                'sla_attendant_first_response_minutes',
                'sla_notify_responsible_after_minutes',
                'sla_notify_attendant_after_minutes',
            ] as $column) {
                if (Schema::hasColumn('departments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
