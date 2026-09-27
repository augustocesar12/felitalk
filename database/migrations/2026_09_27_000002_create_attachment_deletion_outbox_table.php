<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachment_deletion_outbox', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('conversation_attachment_id')->nullable()->index();
            $table->uuid('organization_storage_uuid')->nullable()->index();
            $table->string('object_type', 32)->default('attachment');
            $table->string('storage_disk', 64);
            $table->text('storage_path');
            $table->char('object_key_hash', 64)->unique();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('reason', 100);
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable()->index();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->string('last_error_code', 160)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachment_deletion_outbox');
    }
};
