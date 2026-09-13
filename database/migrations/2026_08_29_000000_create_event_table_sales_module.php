<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->boolean('event_table_sales_enabled')->default(false)->after('payment_enabled');
        });

        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('location')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('sales_start_at');
            $table->dateTime('sales_end_at');
            $table->string('status', 30)->default('draft');
            $table->unsignedInteger('lock_minutes')->default(60);
            $table->string('allocation_strategy', 40)->default('contiguous_preferred');
            $table->boolean('allow_split_tables')->default(true);
            $table->boolean('available_to_all_enabled_departments')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'sales_start_at', 'sales_end_at'], 'events_sales_window_idx');
        });

        Schema::create('event_department', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['event_id', 'department_id']);
        });

        Schema::create('event_sectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 30);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price');
            $table->unsignedInteger('capacity_per_table')->default(1);
            $table->unsignedInteger('sequence')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['event_id', 'code']);
            $table->index(['event_id', 'is_active', 'sequence']);
        });

        Schema::create('event_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained('event_sectors')->cascadeOnDelete();
            $table->string('number', 80);
            $table->unsignedInteger('sequence');
            $table->unsignedInteger('capacity')->default(1);
            $table->unsignedBigInteger('price_override')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_blocked')->default(false);
            $table->decimal('x', 10, 2)->nullable();
            $table->decimal('y', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();
            $table->decimal('rotation', 8, 2)->default(0);
            $table->string('shape', 30)->default('rectangle');
            $table->foreignId('sold_payment_id')->nullable()->constrained('conversation_payments')->nullOnDelete();
            $table->timestamp('sold_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'sector_id', 'sequence'], 'event_tables_sequence_unique');
            $table->unique(['event_id', 'number']);
            $table->index(['sector_id', 'is_active', 'is_blocked', 'sold_at'], 'event_tables_availability_idx');
        });

        Schema::create('event_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 40)->default('open');
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('checkout_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'status', 'expires_at']);
            $table->index(['event_id', 'department_id', 'status']);
        });

        Schema::create('event_cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained('event_sectors')->restrictOnDelete();
            $table->unsignedBigInteger('unit_amount');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('subtotal');
            $table->string('status', 30)->default('active');
            $table->timestamps();

            $table->index(['event_cart_id', 'sector_id']);
        });

        Schema::create('event_cart_item_table', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_cart_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_table_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['event_cart_item_id', 'event_table_id'], 'event_cart_item_table_unique');
            $table->index('event_table_id');
        });

        Schema::create('event_table_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_table_id')->constrained()->restrictOnDelete();
            $table->foreignId('event_cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_cart_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('status', 40)->default('active');
            $table->timestamp('locked_at');
            $table->timestamp('expires_at');
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 80)->nullable();
            $table->timestamps();

            $table->index(['event_table_id', 'status', 'expires_at'], 'event_table_locks_active_idx');
            $table->index(['event_cart_id', 'status']);
        });

        $paymentColumnAnchor = Schema::hasColumn('conversation_payments', 'product_id')
            ? 'product_id'
            : 'created_by';

        Schema::table('conversation_payments', function (Blueprint $table) use ($paymentColumnAnchor) {
            $table->string('source', 50)->default('standard_sale')->after($paymentColumnAnchor);
            $table->foreignId('event_cart_id')->nullable()->after('source')->constrained()->nullOnDelete();
            $table->unique('event_cart_id');
            $table->index(['source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->dropForeign(['event_cart_id']);
            $table->dropUnique(['event_cart_id']);
            $table->dropIndex(['source', 'status']);
            $table->dropColumn(['event_cart_id', 'source']);
        });

        Schema::dropIfExists('event_table_locks');
        Schema::dropIfExists('event_cart_item_table');
        Schema::dropIfExists('event_cart_items');
        Schema::dropIfExists('event_carts');
        Schema::dropIfExists('event_tables');
        Schema::dropIfExists('event_sectors');
        Schema::dropIfExists('event_department');
        Schema::dropIfExists('events');

        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn('event_table_sales_enabled');
        });
    }
};
