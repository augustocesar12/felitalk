<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('departments', 'parent_department_id')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->foreignId('parent_department_id')->nullable()->after('organization_id')->constrained('departments')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('departments', 'hierarchy_name')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->string('hierarchy_name')->nullable()->after('description');
            });
        }

        $this->ensureIndex('departments', 'departments_org_parent_idx', function () {
            Schema::table('departments', function (Blueprint $table) {
                $table->index(['organization_id', 'parent_department_id'], 'departments_org_parent_idx');
            });
        });

        if (! Schema::hasColumn('department_user', 'job_title')) {
            Schema::table('department_user', function (Blueprint $table) {
                $table->string('job_title')->nullable()->after('role');
            });
        }

        if (! Schema::hasColumn('department_user', 'hierarchy_level')) {
            Schema::table('department_user', function (Blueprint $table) {
                $table->integer('hierarchy_level')->default(100)->after('job_title');
            });
        }

        if (! Schema::hasColumn('department_user', 'can_view_descendant_histories')) {
            Schema::table('department_user', function (Blueprint $table) {
                $table->boolean('can_view_descendant_histories')->default(false)->after('hierarchy_level');
            });
        }

        $this->ensureIndex('department_user', 'dept_user_hierarchy_active_idx', function () {
            Schema::table('department_user', function (Blueprint $table) {
                $table->index(['department_id', 'hierarchy_level', 'is_active'], 'dept_user_hierarchy_active_idx');
            });
        });

        if (! Schema::hasColumn('conversation_messages', 'department_id')) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->foreignId('department_id')->nullable()->after('conversation_id')->constrained('departments')->nullOnDelete();
            });
        }

        $this->ensureIndex('conversation_messages', 'conv_msg_org_dept_created_idx', function () {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->index(['organization_id', 'department_id', 'created_at'], 'conv_msg_org_dept_created_idx');
            });
        });

        if (! Schema::hasColumn('conversation_events', 'department_id')) {
            Schema::table('conversation_events', function (Blueprint $table) {
                $table->foreignId('department_id')->nullable()->after('conversation_id')->constrained('departments')->nullOnDelete();
            });
        }

        $this->ensureIndex('conversation_events', 'conv_evt_org_dept_created_idx', function () {
            Schema::table('conversation_events', function (Blueprint $table) {
                $table->index(['organization_id', 'department_id', 'created_at'], 'conv_evt_org_dept_created_idx');
            });
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('
                UPDATE conversation_messages
                SET department_id = (
                    SELECT conversations.current_department_id
                    FROM conversations
                    WHERE conversations.id = conversation_messages.conversation_id
                )
                WHERE department_id IS NULL
            ');

            DB::statement('
                UPDATE conversation_events
                SET department_id = COALESCE(
                    to_department_id,
                    from_department_id,
                    (
                        SELECT conversations.current_department_id
                        FROM conversations
                        WHERE conversations.id = conversation_events.conversation_id
                    )
                )
                WHERE department_id IS NULL
            ');
        } else {
            DB::statement('
                UPDATE conversation_messages cm
                INNER JOIN conversations c ON c.id = cm.conversation_id
                SET cm.department_id = c.current_department_id
                WHERE cm.department_id IS NULL
            ');

            DB::statement('
                UPDATE conversation_events ce
                INNER JOIN conversations c ON c.id = ce.conversation_id
                SET ce.department_id = COALESCE(ce.to_department_id, ce.from_department_id, c.current_department_id)
                WHERE ce.department_id IS NULL
            ');
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('conversation_events', 'conv_evt_org_dept_created_idx')) {
            Schema::table('conversation_events', function (Blueprint $table) {
                $table->dropIndex('conv_evt_org_dept_created_idx');
            });
        }

        if (Schema::hasColumn('conversation_events', 'department_id')) {
            Schema::table('conversation_events', function (Blueprint $table) {
                $table->dropConstrainedForeignId('department_id');
            });
        }

        if ($this->hasIndex('conversation_messages', 'conv_msg_org_dept_created_idx')) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->dropIndex('conv_msg_org_dept_created_idx');
            });
        }

        if (Schema::hasColumn('conversation_messages', 'department_id')) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->dropConstrainedForeignId('department_id');
            });
        }

        if ($this->hasIndex('department_user', 'dept_user_hierarchy_active_idx')) {
            Schema::table('department_user', function (Blueprint $table) {
                $table->dropIndex('dept_user_hierarchy_active_idx');
            });
        }

        Schema::table('department_user', function (Blueprint $table) {
            $columns = array_values(array_filter([
                Schema::hasColumn('department_user', 'job_title') ? 'job_title' : null,
                Schema::hasColumn('department_user', 'hierarchy_level') ? 'hierarchy_level' : null,
                Schema::hasColumn('department_user', 'can_view_descendant_histories') ? 'can_view_descendant_histories' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        if ($this->hasIndex('departments', 'departments_org_parent_idx')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->dropIndex('departments_org_parent_idx');
            });
        }

        if (Schema::hasColumn('departments', 'parent_department_id')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('parent_department_id');
            });
        }

        if (Schema::hasColumn('departments', 'hierarchy_name')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->dropColumn('hierarchy_name');
            });
        }
    }

    private function ensureIndex(string $table, string $indexName, callable $callback): void
    {
        if ($this->hasIndex($table, $indexName)) {
            return;
        }

        $callback();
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
