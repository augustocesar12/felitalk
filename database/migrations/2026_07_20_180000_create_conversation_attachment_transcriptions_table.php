<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_attachment_transcriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('conversation_message_id')->nullable();
            $table->unsignedBigInteger('conversation_attachment_id');
            $table->string('provider', 60)->default('openai');
            $table->string('model', 100)->nullable();
            $table->string('status', 30)->default('pending');
            $table->longText('transcript')->nullable();
            $table->longText('searchable_text')->nullable();
            $table->string('language', 10)->nullable();
            $table->json('segments')->nullable();
            $table->decimal('duration_seconds', 10, 2)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->decimal('estimated_cost_usd', 12, 6)->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique('conversation_attachment_id', 'conv_attach_trans_attachment_unique');
            $table->index(['organization_id', 'status', 'created_at'], 'conv_attach_trans_org_status_idx');
            $table->index(['conversation_id', 'status'], 'conv_attach_trans_conversation_idx');

            $table->foreign('organization_id', 'conv_attach_trans_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('conversation_id', 'conv_attach_trans_conv_fk')
                ->references('id')->on('conversations')->cascadeOnDelete();
            $table->foreign('conversation_message_id', 'conv_attach_trans_msg_fk')
                ->references('id')->on('conversation_messages')->nullOnDelete();
            $table->foreign('conversation_attachment_id', 'conv_attach_trans_attach_fk')
                ->references('id')->on('conversation_attachments')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_attachment_transcriptions');
    }
};
