<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * For people reading the database: which settings are public and which are secret, without their values.
 * A view and not a column, because older clients of these tables write back every column they read.
 */
return new class () extends Migration {
    private const array SOURCES = [
        'app' => ['apps_settings', 'apps_id'],
        'company' => ['companies_settings', 'companies_id'],
        'user' => ['user_config', 'users_id'],
    ];

    public function up(): void
    {
        $selects = [];

        foreach (self::SOURCES as $type => [$table, $owner]) {
            $selects[] = "select '{$type}' as type, {$owner} as owner_id, name, is_public,
                coalesce(value like 'enc:kanvas:v1:%', 0) as is_secret, updated_at from {$table}";
        }

        DB::statement(
            'create or replace sql security invoker view settings_visibility as ' . implode(' union all ', $selects)
        );
    }

    public function down(): void
    {
        DB::statement('drop view if exists settings_visibility');
    }
};
