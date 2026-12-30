<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Contracts;

/**
 * An agent that, called as another agent's tool, answers with something other than a chat reply:
 * a classifier hands back its verdict in fixed fields instead of prose.
 */
interface AnswersAsTool
{
    public function answerAsTool(string $request): string;
}
