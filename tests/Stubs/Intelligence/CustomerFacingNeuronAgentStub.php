<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;

/**
 * The generic stub with the customer marker and nothing else: no rollup history and no lead summary,
 * so its turn needs no provider key and answers on a fresh database.
 */
class CustomerFacingNeuronAgentStub extends SalesNeuronAgentStub implements ConversesWithCustomer
{
}
