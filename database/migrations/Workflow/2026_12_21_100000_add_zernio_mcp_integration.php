<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Connectors\Mcp\Handlers\McpHandler;
use Kanvas\Workflow\Enums\IntegrationTypeEnum;

/**
 * Zernio's hosted server (v2) — an all-in-one business platform: social posts, account management,
 * analytics, ads, messaging, automations, commerce, calendar, files, campaigns and money, driven through
 * 26 pinned operations plus a generic `search_operations` → `call_operation` dispatcher (same shape as
 * Markifact) and three help tools (`docs_search`, `zernio_overview`, `support_ask`).
 *
 * Probed 2026-12-21. `initialize` → 401 naming the path-aware protected-resource document → authorization
 * server `https://zernio.com`, RFC 8414 and OIDC both at its root. `token_endpoint_auth_methods_supported`
 * includes `none`, so public clients work; `grant_types_supported` includes `refresh_token` with no
 * `offline_access` scope advertised anywhere — a refresh token is issued without requesting one (unlike
 * Google/Granola). `/api/oauth/register` took an arbitrary https callback on the first try as a public
 * client — open dynamic registration, no allow-list (not the Vercel kind), no hand-made client needed.
 * `/oauth/authorize` sends straight to sign-in before checking scope or resource, so neither is validated
 * here — same as Markifact/HeyGen/Apollo; unverified until a real consent.
 *
 * **Scope is deliberately narrowed.** The resource advertises 24 scopes (every category has a `:read` and
 * a `:write`, except `contacts` which is read-only). This row requests every `:read` plus the
 * non-financial `:write`s (posts, accounts, messaging, automations, calendar, files) and leaves out
 * `ads:write`, `commerce:write`, `money:write`, `campaigns:write` and `analytics:write` — the categories
 * where a misfired tool call spends the client's ad budget, places a real order, or moves money, with no
 * human-in-the-loop gate enforced anywhere in the MCP call path (the catalog description can only *ask*
 * the model to confirm first). Mercury (a bank) made the same call for the same reason: read + a narrow
 * write set, never the financial write scopes the vendor advertises. Widening this is a deliberate later
 * decision once a live connection proves what each write operation actually does, not a day-one default.
 *
 * Async jobs: the docs name `publishNow: true` as triggering a background job polled via `get_job`, but the
 * exact id/status field names are unconfirmed (`tools/list` needs a live token). Declare
 * `metadata.async_jobs.publish_post` (or whichever pinned tool takes `publishNow`) once the first real
 * `tools/list` names them — do not guess the field names here.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const string NAME = 'zernio_mcp';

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
                'vendor' => 'Zernio',
                'transport' => 'http',
                'url' => 'https://mcp.zernio.com/v2/mcp',
                'auth_methods' => [
                    'oauth',
                    'bearer',
                ],
                'oauth' => [
                    'scopes' => [
                        'posts:read',
                        'posts:write',
                        'accounts:read',
                        'accounts:write',
                        'analytics:read',
                        'ads:read',
                        'messaging:read',
                        'messaging:write',
                        'automations:read',
                        'automations:write',
                        'commerce:read',
                        'calendar:read',
                        'calendar:write',
                        'files:read',
                        'files:write',
                        'campaigns:read',
                        'money:read',
                        'contacts:read',
                    ],
                ],
                'prefix' => 'zernio',
                'exclude' => [],
                'timeout_ms' => 20000,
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
