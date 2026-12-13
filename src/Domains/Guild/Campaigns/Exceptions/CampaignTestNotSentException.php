<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The draft was fine and the email did not go (no connection to send from, the provider refused it):
 * nothing the caller can fix by changing the campaign, unlike every other ValidationException here.
 */
final class CampaignTestNotSentException extends ValidationException
{
}
