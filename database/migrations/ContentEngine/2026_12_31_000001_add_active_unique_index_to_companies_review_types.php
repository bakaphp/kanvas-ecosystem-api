<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    protected $connection = 'content_engine';

    private const TABLE = 'companies_review_types';
    private const IDENTITY = ['companies_id', 'companies_branches_id', 'review_types_id'];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $schema = $db->getSchemaBuilder();
        $columns = array_column($schema->getColumns(self::TABLE), null, 'name');
        $required = [...self::IDENTITY, 'id', 'is_deleted', 'link', 'config', 'created_at', 'updated_at'];
        $missing = array_diff($required, array_keys($columns));
        if ($missing || ! $schema->hasColumns('review_types', ['id', 'name', 'is_deleted'])) {
            throw new RuntimeException('Unexpected ContentEngine review schema. Missing mapping columns: ' . implode(', ', $missing));
        }

        $duplicates = $db->table(self::TABLE)->useWritePdo()
            ->select(self::IDENTITY)
            ->selectRaw('COUNT(*) AS total, GROUP_CONCAT(id ORDER BY id) AS row_ids')
            ->where('is_deleted', 0)
            ->groupBy(...self::IDENTITY)
            ->havingRaw('COUNT(*) > 1')
            ->get();
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Duplicate active companies_review_types: ' . $duplicates->toJson());
        }

        foreach ([...self::IDENTITY, 'is_deleted'] as $key) {
            if ($columns[$key]['nullable'] || ! str_contains($columns[$key]['type_name'], 'int')) {
                throw new RuntimeException("Expected a non-null integer column: {$key}");
            }
        }
        if (! $columns['config']['nullable'] || ! $columns['id']['auto_increment']) {
            throw new RuntimeException('Expected nullable config and auto-increment id.');
        }
        foreach ($schema->getIndexes(self::TABLE) as $index) {
            if ($index['unique'] && ! array_diff(self::IDENTITY, $index['columns'])) {
                throw new RuntimeException('Review existing uniqueness before deployment: ' . $index['name']);
            }
        }

        // One ALTER prevents a failed index build leaving the generated column behind.
        $table = $db->getQueryGrammar()->wrapTable(self::TABLE);
        $db->statement("ALTER TABLE {$table}
            ADD COLUMN active_unique_key TINYINT GENERATED ALWAYS AS
                (CASE WHEN is_deleted = 0 THEN 1 ELSE NULL END) STORED,
            ADD UNIQUE INDEX companies_review_types_active_unique
                (companies_id, companies_branches_id, review_types_id, active_unique_key)");
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);
        $table = $db->getQueryGrammar()->wrapTable(self::TABLE);
        $db->statement("ALTER TABLE {$table}
            DROP INDEX companies_review_types_active_unique, DROP COLUMN active_unique_key");
    }
};
