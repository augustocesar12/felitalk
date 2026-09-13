<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_webhooks', function (Blueprint $table) {
            // Laravel's encrypted representation is substantially longer than
            // the original HMAC secret and can exceed VARCHAR(255).
            $table->text('secret')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('automation_webhooks', function (Blueprint $table) {
            $table->string('secret')->nullable()->change();
        });
    }
};
