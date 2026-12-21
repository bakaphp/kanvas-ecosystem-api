<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Granola meeting notes into the company orchestrator, connected through the shared
 * `integrationCompany` mutation. Separate from the `granola_mcp` row, which lets an agent read the
 * signed-in person's notes on demand.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const string NAME = 'granola';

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
            'handler' => 'Kanvas\\Connectors\\Granola\\Handlers\\GranolaHandler',
            'apps_id' => 0,
            'config' => json_encode([
                'api_key' => ['type' => 'password', 'required' => true],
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
            ->delete();
    }
};
