<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Granola\Enums;

enum ConfigurationEnum: string
{
    /** A Granola workspace or personal API key (`grn_…`), stored encrypted. Every note is fetched with it. */
    case API_KEY = 'granola_api_key';

    /** The `whsec_…` secret Granola returns once, when the webhook endpoint is created. Encrypted. */
    case SIGNING_SECRET = 'granola_webhook_signing_secret';

    /** The `whe_…` id of the endpoint we registered, so a reconnect or disconnect can delete it. */
    case WEBHOOK_ENDPOINT_ID = 'granola_webhook_endpoint_id';

    /** The endpoint's scopes, comma-separated: `workspace` (workspace key) or `personal,public` (personal key). */
    case WEBHOOK_SCOPES = 'granola_webhook_scopes';
}
