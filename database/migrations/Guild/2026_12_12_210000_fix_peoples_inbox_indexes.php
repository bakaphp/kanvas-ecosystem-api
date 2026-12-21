<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The inbox list is `peoples(where: ACTIVE_LEADS_COUNT > 0, orderBy: LAST_MESSAGE_AT DESC, CREATED_AT DESC)`.
 *
 * The single-column `is_deleted` index made MySQL intersect it with the tenant index, reading every
 * non-deleted row in the table before filtering to one company (582k index entries to return 2 rows).
 * One value covers nearly every row, so it helps no query.
 *
 * peoples_tenant_last_message_at_idx ended at last_message_at, so the created_at tie-break sorted
 * every person in the company. The replacement carries created_at, so the reverse scan stops at the
 * page size, and active_leads_count, so the count is answered from the index.
 *
 * On a 860k-row copy, 22k-person company: page 241ms -> 9ms, count 116ms -> 4ms. The ADD INDEX is
 * online but runs for minutes on a large table; every step is skipped when already applied, so this
 * can be run by hand ahead of a deploy.
 */
return new class () extends Migration {
    private const string INBOX_INDEX = 'peoples_tenant_inbox_idx';
    private const string LAST_MESSAGE_INDEX = 'peoples_tenant_last_message_at_idx';
    private const string IS_DELETED_INDEX = 'is_deleted';

    public function up(): void
    {
        if (! $this->hasIndex(self::INBOX_INDEX)) {
            Schema::connection('crm')->table('peoples', function (Blueprint $table) {
                $table->index(
                    [
                        'apps_id',
                        'companies_id',
                        'is_deleted',
                        'last_message_at',
                        'created_at',
                        'active_leads_count',
                    ],
                    self::INBOX_INDEX
                );
            });
        }

        foreach ([self::LAST_MESSAGE_INDEX, self::IS_DELETED_INDEX] as $index) {
            if ($this->hasIndex($index)) {
                Schema::connection('crm')->table('peoples', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
    }

    public function down(): void
    {
        if (! $this->hasIndex(self::LAST_MESSAGE_INDEX)) {
            Schema::connection('crm')->table('peoples', function (Blueprint $table) {
                $table->index(
                    ['apps_id', 'companies_id', 'is_deleted', 'last_message_at'],
                    self::LAST_MESSAGE_INDEX
                );
            });
        }

        if (! $this->hasIndex(self::IS_DELETED_INDEX)) {
            Schema::connection('crm')->table('peoples', function (Blueprint $table) {
                $table->index('is_deleted', self::IS_DELETED_INDEX);
            });
        }

        if ($this->hasIndex(self::INBOX_INDEX)) {
            Schema::connection('crm')->table('peoples', fn (Blueprint $table) => $table->dropIndex(self::INBOX_INDEX));
        }
    }

    private function hasIndex(string $index): bool
    {
        return Schema::connection('crm')->hasIndex('peoples', $index);
    }
};
