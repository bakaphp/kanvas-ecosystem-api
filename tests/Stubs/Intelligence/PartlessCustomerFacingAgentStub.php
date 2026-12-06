<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;

/**
 * A customer-facing agent whose every turn fails, so the turn ends on the persona's fallback.
 */
class PartlessCustomerFacingAgentStub extends PartlessNeuronAgentStub implements ConversesWithCustomer
{
}
