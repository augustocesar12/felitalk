<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_message_id')->constrained('conversation_messages')->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('whatsapp_instance_id')->nullable()->constrained('whatsapp_instances')->nullOnDelete();
            $table->string('direction', 20);
            $table->string('media_type', 30);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('storage_disk', 50)->default('local');
            $table->string('storage_path');
            $table->string('stored_name');
            $table->string('display_name');
            $table->string('original_name')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'department_id', 'direction'], 'conv_attach_org_dept_dir_idx');
            $table->index(['conversation_message_id', 'media_type'], 'conv_attach_msg_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_attachments');
    }
};
