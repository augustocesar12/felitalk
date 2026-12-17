<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_workspace_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_message_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('ordinal')->default(0);
            $table->unsignedBigInteger('related_record_id')->nullable();
            $table->string('kind', 32);
            $table->string('state', 16);
            $table->string('subject', 150)->nullable();
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
            $table->unique(['assistant_message_id', 'ordinal']);
            $table->index(['organization_id', 'assistant_workspace_id', 'kind', 'state'], 'assistant_records_scope');
        });
        Schema::create('assistant_record_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_record_id')->constrained()->restrictOnDelete();
            $table->string('actor', 150);
            $table->text('reason');
            $table->json('before');
            $table->json('after');
            $table->timestamps();
        });
        Schema::create('assistant_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('assistant_message_id')->unique()->constrained()->restrictOnDelete();
            $table->string('storage_disk', 50);
            $table->string('storage_path', 500);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->string('sha256', 64);
            $table->timestamps();
            $table->index(['organization_id', 'sha256']);
        });
        Schema::create('assistant_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_message_id')->unique()->constrained()->restrictOnDelete();
            $table->string('state', 32)->default('claimed');
            $table->string('provider_message_id', 150)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['assistant_outbox', 'assistant_attachments', 'assistant_record_revisions', 'assistant_records'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
