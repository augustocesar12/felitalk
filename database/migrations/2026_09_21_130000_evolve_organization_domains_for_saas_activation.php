<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_domains', function (Blueprint $table) {
            $table->string('type', 30)->default('custom')->after('domain');
            $table->string('ssl_status', 30)->default('pending')->after('status');
        });

        DB::table('organization_domains')->where('status', 'pending')->update(['status' => 'pending_verification']);
        DB::table('organization_domains')->where('status', 'verified')->update(['status' => 'active', 'ssl_status' => 'active']);
    }

    public function down(): void
    {
        DB::table('organization_domains')->where('status', 'pending_verification')->update(['status' => 'pending']);
        DB::table('organization_domains')->where('status', 'active')->update(['status' => 'verified']);
        Schema::table('organization_domains', fn (Blueprint $table) => $table->dropColumn(['type', 'ssl_status']));
    }
};
