<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Contracts;

/**
 * A HasConversationHuman tool whose answer only the person asking may read. A mention, a board or a
 * shared channel posts the reply where other members see it, so there `MergesRegisteredTools` hands the
 * tool no human, whatever that person's rights.
 */
interface RequiresOwnChat extends RequiresPersonPresent
{
}
