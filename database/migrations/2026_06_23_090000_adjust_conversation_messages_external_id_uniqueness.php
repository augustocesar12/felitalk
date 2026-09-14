<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_UNIQUE = 'conversation_messages_organization_id_external_message_id_unique';

    private const NEW_UNIQUE = 'conv_msg_org_instance_external_unique';

    public function up(): void
    {
        if ($this->hasIndex('conversation_messages', self::LEGACY_UNIQUE)) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->dropUnique(self::LEGACY_UNIQUE);
            });
        }

        if (! $this->hasIndex('conversation_messages', self::NEW_UNIQUE)) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->unique(
                    ['organization_id', 'whatsapp_instance_id', 'external_message_id'],
                    self::NEW_UNIQUE
                );
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('conversation_messages', self::NEW_UNIQUE)) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->dropUnique(self::NEW_UNIQUE);
            });
        }

        if (! $this->hasIndex('conversation_messages', self::LEGACY_UNIQUE)) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->unique(
                    ['organization_id', 'external_message_id'],
                    self::LEGACY_UNIQUE
                );
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('{$table}')");

            return collect($indexes)->contains(fn ($index) => ($index->name ?? null) === $indexName);
        }

        if ($driver === 'mysql') {
            $result = DB::selectOne(
                'SELECT COUNT(*) AS aggregate
                 FROM information_schema.statistics
                 WHERE table_schema = DATABASE()
                   AND table_name = ?
                   AND index_name = ?',
                [$table, $indexName]
            );

            return ((int) ($result->aggregate ?? 0)) > 0;
        }

        return false;
    }
};
