<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Enums;

/**
 * Which defaults a person's AI state was last reset to: their current open lead's, the company's
 * pair for a person whose leads are all closed, or the company's pair for a person with no lead.
 */
enum PeopleAiContextEnum: string
{
    case OPEN = 'open';
    case CLOSED = 'closed';
    case NO_LEAD = 'no_lead';
}
