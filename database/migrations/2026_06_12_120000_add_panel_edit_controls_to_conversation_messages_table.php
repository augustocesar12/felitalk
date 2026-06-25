<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->text('original_body')->nullable()->after('body');
            $table->timestamp('edited_at')->nullable()->after('read_at');
            $table->foreignId('edited_by')->nullable()->after('edited_at')->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->nullable()->after('edited_by');
            $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('users')->nullOnDelete();

            $table->index(['conversation_id', 'deleted_at']);
            $table->index(['organization_id', 'edited_at']);
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropConstrainedForeignId('edited_by');
            $table->dropIndex(['conversation_id', 'deleted_at']);
            $table->dropIndex(['organization_id', 'edited_at']);
            $table->dropColumn([
                'original_body',
                'edited_at',
                'deleted_at',
            ]);
        });
    }
};
