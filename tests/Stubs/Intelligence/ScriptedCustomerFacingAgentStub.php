<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;

/**
 * A customer-facing agent whose answers a test writes turn by turn (ScriptedNeuronProvider::script()).
 */
class ScriptedCustomerFacingAgentStub extends ScriptedNeuronAgentStub implements ConversesWithCustomer
{
}
