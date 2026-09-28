<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('customer_company_id')
                ->nullable()
                ->after('contact_id')
                ->constrained()
                ->nullOnDelete();
            $table->index(['organization_id', 'customer_company_id', 'last_message_at'], 'conversations_company_activity_idx');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_company_activity_idx');
            $table->dropConstrainedForeignId('customer_company_id');
        });
    }
};
