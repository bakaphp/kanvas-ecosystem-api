<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Contracts;

/**
 * A HasConversationHuman or GuardsAdminForTool tool that acts only for a person who is in the conversation right now.
 * `MergesRegisteredTools` hands it `personAtKeyboard()` instead of `requestingHuman()`: on a
 * scheduled wake, a plan worker or an inbound receiver the turn runs as a real person who isn't
 * there, and nobody may say yes on their behalf. The tool gets no human on those turns.
 */
interface RequiresPersonPresent
{
}
