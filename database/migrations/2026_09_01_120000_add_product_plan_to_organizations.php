<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('plan', 30)->default('essential')->after('timezone');
            $table->json('enabled_addons')->nullable()->after('plan');
        });

        DB::table('organizations')->update([
            'plan' => 'pro',
            'enabled_addons' => json_encode(array_keys(config('product.addons', []))),
        ]);
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['enabled_addons', 'plan']);
        });
    }
};
