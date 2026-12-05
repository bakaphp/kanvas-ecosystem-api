<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Connectors\Mcp\Handlers\McpHandler;
use Kanvas\Workflow\Enums\IntegrationTypeEnum;

/**
 * Markifact's hosted server: one door to the marketing platforms a workspace has connected (Google and Meta
 * Ads, GA4, Search Console, LinkedIn, TikTok, Sheets, ...), driven through seven generic tools: find an
 * operation, read its inputs, run it read-only or as a write, list the connections, and read the files a
 * report produces.
 *
 * Probed 2026-12-05. `initialize` → 401 naming the origin-level protected-resource document (the path-aware
 * one answers the same) → authorization server `www.markifact.com`, RFC 8414 and OIDC both at its root, PKCE
 * S256, public clients only. `/oauth/register` took the payload Kanvas sends with an arbitrary https callback
 * first try, so it is one click, but answered with `authorization_code` alone: no refresh token comes back,
 * and an agent reconnects when its token expires. `/oauth/authorize` sends to sign-in before it checks
 * anything, so the scope is unverified until a real consent; the resource advertises none and the
 * authorization server lists `mcp`, `openid`, `email`, so the row asks for `mcp`. A token copied from the
 * workspace's MCP server page is a plain bearer.
 *
 * Writes stay in: `run_write_operation` is the reason to connect an ad account at all. What it may touch is
 * set on Markifact's side (operations, read-only access, which connections and accounts), and the catalog
 * text makes the agent confirm before every write.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const string NAME = 'markifact_mcp';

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
            'handler' => McpHandler::class,
            'type' => IntegrationTypeEnum::MCP->value,
            'apps_id' => 0,
            'config' => json_encode([]),
            'metadata' => json_encode([
                'vendor' => 'Markifact',
                'transport' => 'http',
                'url' => 'https://api.markifact.com/mcp',
                'auth_methods' => [
                    'oauth',
                    'bearer',
                ],
                'oauth' => [
                    'scopes' => ['mcp'],
                ],
                'prefix' => 'markifact',
                'exclude' => [],
                'timeout_ms' => 60000,
                'url_per_connection' => false,
            ]),
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('workflow')->table('integrations')
            ->where('name', self::NAME)
            ->where('type', IntegrationTypeEnum::MCP->value)
            ->where('apps_id', 0)
            ->delete();
    }
};
