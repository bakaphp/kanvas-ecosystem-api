<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * With the single-column `is_deleted` index present MySQL intersects it with apps_id_companies_id
 * for a company's message list, reading every non-deleted message in the table before it filters to
 * one company, then sorts. Without it the same query takes ix_messages_analytics, which filters and
 * orders in one reverse scan: page 47ms -> 0.4ms and count 36ms -> 5ms on a 240k-row copy, for a
 * company with 5k messages. One value covers nearly every row, so the index helps no query.
 */
return new class () extends Migration {
    private const string IS_DELETED_INDEX = 'is_deleted';

    public function up(): void
    {
        if (! Schema::connection('social')->hasIndex('messages', self::IS_DELETED_INDEX)) {
            return;
        }

        Schema::connection('social')->table('messages', function (Blueprint $table) {
            $table->dropIndex(self::IS_DELETED_INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::connection('social')->hasIndex('messages', self::IS_DELETED_INDEX)) {
            return;
        }

        Schema::connection('social')->table('messages', function (Blueprint $table) {
            $table->index('is_deleted', self::IS_DELETED_INDEX);
        });
    }
};
