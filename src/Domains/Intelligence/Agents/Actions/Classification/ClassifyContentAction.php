<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Classification;

use Illuminate\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Classification\ClassifierAgent;
use Kanvas\Intelligence\Agents\Neuron\Factories\NeuronAgentFactory;
use Kanvas\Users\Models\Users;

/**
 * One classification by a classifier agent, on a thread of its own so no earlier verdict is in front
 * of the model when it reads the next content.
 */
class ClassifyContentAction
{
    public function __construct(
        protected Agent $agent,
        protected Users $user,
    ) {
    }

    /**
     * @return array<string, mixed> the fields the agent's prompt describes in its output section
     */
    public function execute(string $content): array
    {
        $handler = NeuronAgentFactory::fromAgent(
            agent: $this->agent,
            threadId: 'classifier-' . Str::uuid7(),
            user: $this->user,
        );

        if (! $handler instanceof ClassifierAgent) {
            throw new ValidationException(
                'Agent ' . $this->agent->getId() . ' is not a classifier agent.'
            );
        }

        return $handler->classify($content);
    }
}
