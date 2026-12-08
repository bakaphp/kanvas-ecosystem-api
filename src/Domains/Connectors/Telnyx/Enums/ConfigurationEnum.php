<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx\Enums;

/**
 * Read from the company first and the app second (`Client::forCompany()`), so one app-level Telnyx
 * account can serve every company that has none of its own.
 */
enum ConfigurationEnum: string
{
    case API_KEY = 'telnyx_api_key';

    /**
     * The account's Ed25519 public key (Portal → Keys & Credentials → Public Key), base64. Telnyx
     * signs every webhook with the matching private key.
     */
    case PUBLIC_KEY = 'telnyx_public_key';

    case FROM_PHONE_NUMBER = 'telnyx_from_phone_number';
    case MAX_MESSAGE_BODY_LENGTH = 'telnyx_max_message_body_length';
}
