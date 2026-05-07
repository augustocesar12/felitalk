<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('phone')->nullable()->after('registration_code');
            $table->string('email')->nullable()->after('phone');
            $table->string('document')->nullable()->after('email');
            $table->string('contact_type')->default('student')->after('document');
            $table->string('relationship')->nullable()->after('contact_type');
            $table->text('notes')->nullable()->after('relationship');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn([
                'phone',
                'email',
                'document',
                'contact_type',
                'relationship',
                'notes',
            ]);
        });
    }
};
