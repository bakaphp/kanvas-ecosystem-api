<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Connectors\Mcp\Handlers\McpHandler;
use Kanvas\Workflow\Enums\IntegrationTypeEnum;

/**
 * RevenueCat's hosted server — revenue charts and metrics, customers and their subscriptions, and the
 * whole product catalog of a project (apps, products, entitlements, offerings, packages, paywalls,
 * experiments, webhooks), including the plans that create or reprice products on the App Store and
 * Google Play.
 *
 * Probed 2026-11-30: `initialize` → 401 naming `oauth-protected-resource/mcp` → authorization server
 * `https://mcp.revenuecat.ai`, RFC 8414 at the origin root (the OIDC placement 404s), endpoints on
 * `api.revenuecat.com/oauth2`, scopes `*:*:read` and `*:*:read_write`. The metadata lists a registration
 * endpoint, but it refused `{app.url}/v1/oauth/callback` with `invalid_client` — "The client is not
 * registered. Contact support if you need to register a new client." So OAuth needs a client RevenueCat
 * registers by hand, and the row is **bearer only** until one exists: add `oauth` with a `client_key`
 * then, don't pin an authorization server (discovery is clean).
 *
 * The bearer is a RevenueCat API **v2** secret key (`sk_…`). A wrong one is refused at `initialize`
 * with 401, so connecting proves it. The key's own permissions are the real boundary: a read-only key
 * reports and cannot write, whatever the tool list says.
 *
 * `tools/list` with a read-write key: 149 tools, 72 of them read-only, the longest name 44 characters,
 * so every name fits 64 under the prefix.
 *
 * Excluded on purpose:
 *  - the account's sign-in settings (`*-iam-*` writes) — an SSO method or permission changed by an agent
 *    can lock the team out of RevenueCat itself;
 *  - `set-product-store-state` and `upload-product-store-state-screenshot` — deprecated by the vendor,
 *    and they write to the store with no preview; the plan tools (create, plan, read the diff, apply) do
 *    the same work reviewably;
 *  - `submit-product-feedback` — it sends a message to RevenueCat in the customer's name.
 *
 * No `async_jobs`: planning and applying a store plan do run in the background, but they are followed with
 * `get-product-store-state-plan`, which needs the project id beside the plan id, and the follower passes
 * the job id alone. Measured on two products across 175 territories: planned in about 2 s, applied in under
 * a minute. The
 * catalog description tells the agent to check a few times and then report, not to loop. Revisit if the
 * follower learns to carry a second argument.
 *
 * 30 s like the other reporting servers: chart queries are the slow calls.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const string NAME = 'revenuecat_mcp';

    private const array EXCLUDE = [
        'create-iam-authentication-method',
        'update-iam-authentication-method',
        'delete-iam-authentication-method',
        'update-iam-settings',
        'update-iam-attribute-permissions',
        'set-product-store-state',
        'upload-product-store-state-screenshot',
        'submit-product-feedback',
    ];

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
                'vendor' => 'RevenueCat',
                'transport' => 'http',
                'url' => 'https://mcp.revenuecat.ai/mcp',
                'auth_methods' => ['bearer'],
                'prefix' => 'revenuecat',
                'exclude' => self::EXCLUDE,
                'timeout_ms' => 30000,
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
