<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Services\UnansweredOutreachService;

/**
 * For a tool that writes to a customer: on a turn nobody is at the keyboard for, the send answers to
 * UnansweredOutreachService. A person who asks for a message in the chat decides for themselves.
 */
trait LimitsUnattendedOutreach
{
    private bool $unattendedTurn = false;

    public function onUnattendedTurn(bool $unattended): static
    {
        $this->unattendedTurn = $unattended;

        return $this;
    }

    private function unattendedOutreachTo(Lead $lead): ?UnansweredOutreachService
    {
        return $this->unattendedTurn ? new UnansweredOutreachService($lead) : null;
    }
}
