<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->text('payment_credentials')->nullable()->after('payment_settings');
        });

        DB::table('departments')->select(['id', 'payment_settings'])->orderBy('id')->each(function ($department) {
            $settings = json_decode((string) $department->payment_settings, true) ?: [];
            $credentials = array_filter([
                'api_key' => $settings['api_key'] ?? null,
                'webhook_secret' => $settings['webhook_secret'] ?? null,
            ], fn ($value) => filled($value));
            unset($settings['api_key'], $settings['webhook_secret']);
            DB::table('departments')->where('id', $department->id)->update([
                'payment_settings' => $settings === [] ? null : json_encode($settings),
                'payment_credentials' => $credentials === [] ? null : Crypt::encryptString(json_encode($credentials)),
            ]);
        });

        Schema::table('conversation_payments', function (Blueprint $table) {
            $table->string('payment_method', 30)->nullable()->after('provider');
            $table->text('payment_url')->nullable()->after('pix_copy_paste');
        });

        Schema::create('organization_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('domain')->unique();
            $table->string('verification_token', 64);
            $table->string('status', 20)->default('pending');
            $table->boolean('is_primary')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('fiscal_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 30);
            $table->string('provider_document_id')->nullable()->index();
            $table->string('external_reference')->unique();
            $table->string('status', 30)->default('pending');
            $table->unsignedBigInteger('amount');
            $table->date('effective_date');
            $table->text('service_description');
            $table->text('pdf_url')->nullable();
            $table->text('xml_url')->nullable();
            $table->text('error_message')->nullable();
            $table->json('provider_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_documents');
        Schema::dropIfExists('organization_domains');
        Schema::table('conversation_payments', fn (Blueprint $table) => $table->dropColumn(['payment_method', 'payment_url']));
        Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('payment_credentials'));
    }
};
