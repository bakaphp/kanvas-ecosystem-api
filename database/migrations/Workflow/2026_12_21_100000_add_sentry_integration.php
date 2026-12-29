<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sentry issues into the company orchestrator, connected through the shared `integrationCompany`
 * mutation with the Internal Integration's Client Secret.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const string NAME = 'sentry';

    public function up(): void
    {
        $exists = DB::connection('workflow')->table('integrations')
            ->where('name', self::NAME)
            ->where('apps_id', 0)
            ->exists();

        if ($exists) {
            return;
        }

        DB::connection('workflow')->table('integrations')->insert([
            'uuid' => (string) Str::uuid(),
            'name' => self::NAME,
            'handler' => 'Kanvas\\Connectors\\Sentry\\Handlers\\SentryHandler',
            'apps_id' => 0,
            'config' => json_encode([
                'client_secret' => ['type' => 'password', 'required' => true],
                'min_level' => ['type' => 'text', 'required' => false],
                'daily_signal_cap' => ['type' => 'text', 'required' => false],
            ]),
            'type' => 'key',
            'is_deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('workflow')->table('integrations')
            ->where('name', self::NAME)
            ->where('apps_id', 0)
            ->whereNotIn('id', DB::connection('workflow')->table('integration_companies')->select('integrations_id'))
            ->delete();
    }
};
