<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('department_user', function (Blueprint $table) {
            $table->boolean('can_manual_sell_event_tables')->default(false);
        });

        Schema::create('event_manual_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->foreignId('event_table_id')->unique()->constrained('event_tables')->restrictOnDelete();
            $table->foreignId('sold_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payment_method', 24);
            $table->string('payment_reference', 100)->nullable();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('BRL');
            $table->string('buyer_name', 255);
            $table->string('buyer_phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('sold_at');
            $table->timestamps();
            $table->index(['organization_id', 'event_id', 'sold_at'], 'manual_sales_event_idx');
            $table->unique(['organization_id', 'payment_method', 'payment_reference'], 'manual_sales_reference_unique');
        });

        Schema::table('event_tables', function (Blueprint $table) {
            $table->foreignId('manual_sale_id')->nullable()->unique()->constrained('event_manual_sales')->nullOnDelete();
        });

        Schema::create('event_table_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_table_id')->constrained('event_tables')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->foreignId('manual_sale_id')->nullable()->constrained('event_manual_sales')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['event_table_id', 'created_at'], 'table_activity_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_table_activities');
        Schema::table('event_tables', fn (Blueprint $table) => $table->dropForeign(['manual_sale_id']));
        Schema::table('event_tables', fn (Blueprint $table) => $table->dropUnique('event_tables_manual_sale_id_unique'));
        Schema::table('event_tables', fn (Blueprint $table) => $table->dropColumn('manual_sale_id'));
        Schema::dropIfExists('event_manual_sales');
        Schema::table('department_user', fn (Blueprint $table) => $table->dropColumn('can_manual_sell_event_tables'));
    }
};
