<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('department_business_hours', 'interval_order')) {
            Schema::table('department_business_hours', function (Blueprint $table) {
                $table->unsignedTinyInteger('interval_order')->default(1)->after('day_of_week');
            });
        }

        if (! Schema::hasColumn('user_business_hours', 'interval_order')) {
            Schema::table('user_business_hours', function (Blueprint $table) {
                $table->unsignedTinyInteger('interval_order')->default(1)->after('day_of_week');
            });
        }

        Schema::table('department_business_hours', function (Blueprint $table) {
            $table->index('department_id', 'dept_hours_department_idx');
        });
        Schema::table('user_business_hours', function (Blueprint $table) {
            $table->index('user_id', 'user_hours_user_idx');
        });

        Schema::table('department_business_hours', function (Blueprint $table) {
            $table->dropUnique('department_business_hours_department_id_day_of_week_unique');
        });
        Schema::table('user_business_hours', function (Blueprint $table) {
            $table->dropUnique('user_business_hours_user_id_day_of_week_unique');
        });

        Schema::table('department_business_hours', function (Blueprint $table) {
            $table->unique(['department_id', 'day_of_week', 'interval_order'], 'dept_hours_day_interval_unique');
            $table->index(['organization_id', 'day_of_week', 'interval_order'], 'dept_hours_org_day_interval_idx');
        });

        Schema::table('user_business_hours', function (Blueprint $table) {
            $table->unique(['user_id', 'day_of_week', 'interval_order'], 'user_hours_day_interval_unique');
            $table->index(['organization_id', 'day_of_week', 'interval_order'], 'user_hours_org_day_interval_idx');
        });
    }

    public function down(): void
    {
        Schema::table('department_business_hours', function (Blueprint $table) {
            $table->dropUnique('dept_hours_day_interval_unique');
            $table->dropIndex('dept_hours_org_day_interval_idx');
            $table->dropIndex('dept_hours_department_idx');
        });

        Schema::table('user_business_hours', function (Blueprint $table) {
            $table->dropUnique('user_hours_day_interval_unique');
            $table->dropIndex('user_hours_org_day_interval_idx');
            $table->dropIndex('user_hours_user_idx');
        });

        Schema::table('department_business_hours', function (Blueprint $table) {
            $table->unique(['department_id', 'day_of_week']);
            if (Schema::hasColumn('department_business_hours', 'interval_order')) {
                $table->dropColumn('interval_order');
            }
        });

        Schema::table('user_business_hours', function (Blueprint $table) {
            $table->unique(['user_id', 'day_of_week']);
            if (Schema::hasColumn('user_business_hours', 'interval_order')) {
                $table->dropColumn('interval_order');
            }
        });
    }
};
