<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

trait HasTurnContext
{
    protected ?string $turnThreadId = null;
    protected ?string $turnId = null;

    /** The person's message this turn; empty when nobody typed it, null when the surface does not say. */
    protected ?string $personSaid = null;

    public function withTurn(?string $threadId, ?string $turnId, ?string $personSaid = null): static
    {
        $this->turnThreadId = $threadId;
        $this->turnId = $turnId;
        $this->personSaid = $personSaid;

        return $this;
    }

    protected function hasTurnContext(): bool
    {
        return $this->turnThreadId !== null && $this->turnId !== null;
    }
}
