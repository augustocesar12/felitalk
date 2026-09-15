<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_change_watermarks', function (Blueprint $table) {
            $table->foreignId('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('purged_through')->default(0);
        });
        Schema::table('users', fn (Blueprint $table) => $table->boolean('new_message_sound')->default(false));
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_change_watermarks');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('new_message_sound'));
    }
};
