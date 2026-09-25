<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_access_sessions', function (Blueprint $table) {
            $table->string('access_mode', 20)->default('view')->after('organization_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('platform_access_sessions', function (Blueprint $table) {
            $table->dropIndex(['access_mode']);
            $table->dropColumn('access_mode');
        });
    }
};
