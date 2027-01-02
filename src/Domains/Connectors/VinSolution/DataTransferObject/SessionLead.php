<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\DataTransferObject;

use Kanvas\Connectors\VinSolution\Leads\Contact;

/**
 * A lead read through the dealer's session, in the shapes the API gives: `$lead` has the keys of
 * `/gateway/v1/lead`, so everything after the read is the same for both.
 */
final readonly class SessionLead
{
    public function __construct(
        public array $lead,
        public Contact $contact,
    ) {
    }
}
