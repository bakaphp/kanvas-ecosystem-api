<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ReadAi\Enums;

enum ConfigurationEnum: string
{
    /** Read.ai's per-webhook signing key, base64, stored encrypted. */
    case SIGNING_KEY = 'read_ai_webhook_signing_key';
}
