<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * Its own type so the agent tools can point the model at create_template / list_templates, which a
 * person in the UI has no use for.
 */
class CampaignTemplateNotFoundException extends ValidationException
{
}
