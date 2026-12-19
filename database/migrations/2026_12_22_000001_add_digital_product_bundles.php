<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_products', function (Blueprint $table) {
            $table->string('kind', 20)->default('file');
        });
        Schema::create('digital_bundle_components', function (Blueprint $table) {
            $table->foreignId('bundle_id')->constrained('digital_products')->restrictOnDelete();
            $table->foreignId('component_id')->constrained('digital_products')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->primary(['bundle_id', 'component_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('digital_products')->where('kind', 'bundle')->exists()) {
            throw new RuntimeException('Existem combos cadastrados. Preserve os dados antes de reverter.');
        }
        Schema::dropIfExists('digital_bundle_components');
        Schema::table('digital_products', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
